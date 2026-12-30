<?php

namespace Tests\Feature;

use App\Models\SessionTokenModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminMovieApiTest extends TestCase
{
    public function test_public_search_pages_do_not_count_catalogue_and_keep_visibility_rules(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('SOUNDEX', fn ($value) => soundex((string) $value));
        foreach (['Aurora', 'The hidden'] as $prefix) {
            for ($number = 1; $number <= 41; $number++) {
                DB::table('movie')->insert([
                    'id' => $prefix.'-'.$number,
                    'title' => sprintf('%s %02d', $prefix, $number),
                    'status' => 'Published', 'isEnable' => true, 'isMizo' => true,
                ]);
            }
            DB::table('movie')->insert([
                'id' => $prefix.'-draft', 'title' => $prefix.' 00',
                'status' => 'Draft', 'isEnable' => true, 'isMizo' => true,
            ]);
        }
        foreach (['Aurora' => 'aurora', 'The hidden' => 'hidden'] as $prefix => $query) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $response = $this->getJson('/api/v4/catalog/items/search?q='.$query.'&page=2')
                ->assertOk();
            $items = $response->json('data');
            $this->assertCount(20, $items);
            $this->assertSame($prefix.'-21', $items[0]['id']);
            $this->assertSame($prefix.'-40', $items[19]['id']);
            $countQueries = array_filter(DB::getQueryLog(), fn ($entry) =>
                str_contains(strtolower($entry['query']), 'count(')
                && str_contains(strtolower($entry['query']), 'movie')
            );
            $this->assertSame([], $countQueries);
            DB::disableQueryLog();
        }
    }

    public function test_public_search_cache_reuses_normalized_queries_between_users_and_isolates_visibility(): void
    {
        DB::table('movie')->insert([
            ['id' => 'cache-mizo', 'title' => 'Cache Mizo', 'status' => 'Published', 'isMizo' => true, 'isChildMode' => true, 'isAgeRestricted' => false],
            ['id' => 'cache-other', 'title' => 'Cache Other', 'status' => 'Published', 'isMizo' => false, 'isChildMode' => true, 'isAgeRestricted' => false],
            ['id' => 'cache-adult', 'title' => 'Cache Adult', 'status' => 'Published', 'isMizo' => true, 'isChildMode' => false, 'isAgeRestricted' => true],
        ]);
        $first = $this->getJson('/api/v4/catalog/items/search?q=cache&user_id=first')->assertOk()->json('data');
        $this->assertCount(2, $first);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $warm = $this->getJson('/api/v4/catalog/items/search?'.http_build_query(['q' => ' CACHE ', 'user_id' => 'second']))
            ->assertOk()->json('data');
        $this->assertSame($first, $warm);
        $this->assertSame([], array_values(array_filter(DB::getQueryLog(), fn ($entry) =>
            str_contains(strtolower($entry['query']), 'from "movie"')
        )));
        DB::disableQueryLog();
        $this->getJson('/api/v4/catalog/items/search?q=cache')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'cache-mizo');
        $this->getJson('/api/v4/catalog/items/search?q=cache&user_id=first&age_restriction=true')
            ->assertOk()->assertJsonCount(3, 'data');
        $this->withHeader('X-Mode', 'kids')->getJson('/api/v4/catalog/items/search?q=cache&user_id=first&age_restriction=true')
            ->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_search_cache_invalidates_cached_misses_and_results_after_catalog_edits(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('SOUNDEX', fn ($value) => soundex((string) $value));
        $url = '/api/v4/catalog/items/search?q=cache';
        $this->getJson($url)->assertNotFound();
        $movie = \App\Models\MovieModel::create([
            'id' => 'cache-new', 'title' => 'Cache new', 'status' => 'Published', 'isEnable' => true, 'isMizo' => true,
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', 'cache-new');
        $movie->update(['status' => 'Draft']);
        $this->getJson($url)->assertNotFound();
    }

    public function test_search_cache_keeps_pages_separate(): void
    {
        for ($number = 1; $number <= 25; $number++) {
            DB::table('movie')->insert([
                'id' => 'cache-'.$number, 'title' => sprintf('Cache %02d', $number), 'status' => 'Published',
            ]);
        }
        $this->getJson('/api/v4/catalog/items/search?q=cache&page=1')
            ->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('data.0.id', 'cache-1');
        $this->getJson('/api/v4/catalog/items/search?q=cache&page=2')
            ->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('data.0.id', 'cache-21');
        $this->getJson('/api/v4/catalog/items/search?q=cache&page=1')
            ->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('data.0.id', 'cache-1');
    }

    public function test_search_cache_retains_results_for_two_minutes_then_rebuilds(): void
    {
        config(['performance_cache.catalog_seconds' => 120]);
        DB::table('movie')->insert(['id' => 'cached', 'title' => 'Cache old', 'status' => 'Published']);
        $url = '/api/v4/catalog/items/search?q=cache';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.title', 'Cache old');
        // A direct import bypasses model invalidation; TTL still bounds reuse.
        DB::table('movie')->where('id', 'cached')->update(['title' => 'Cache new']);
        try {
            $this->travel(61)->seconds();
            $this->getJson($url)->assertOk()->assertJsonPath('data.0.title', 'Cache old');
            $this->travel(60)->seconds();
            $this->getJson($url)->assertOk()->assertJsonPath('data.0.title', 'Cache new');
        } finally {
            $this->travelBack();
        }
    }

    public function test_search_cache_failure_preserves_the_database_fallback(): void
    {
        DB::table('movie')->insert(['id' => 'cached', 'title' => 'Cache fallback', 'status' => 'Published']);
        \Illuminate\Support\Facades\Cache::shouldReceive('store')->once()->andThrow(new \RuntimeException('Cache unavailable'));
        $this->getJson('/api/v4/catalog/items/search?q=cache')->assertOk()->assertJsonPath('data.0.id', 'cached');
    }

    public function test_admin_search_does_not_share_the_public_search_snapshot(): void
    {
        DB::table('movie')->insert([
            ['id' => 'cache-public', 'title' => 'Cache public', 'status' => 'Published'],
            ['id' => 'cache-draft', 'title' => 'Cache draft', 'status' => 'Draft'],
        ]);
        $this->getJson('/api/v4/catalog/items/search?q=cache')->assertOk()->assertJsonCount(1, 'data');
        $this->withHeaders($this->adminHeaders())->getJson('/api/v4/admin/catalog/items/search?q=cache')
            ->assertOk()->assertJsonPath('data.count', 2);
        $this->getJson('/api/v4/catalog/items/search?q=cache')->assertOk()->assertJsonCount(1, 'data');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('session_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('access_token');
            $table->string('refresh_token')->nullable();
            $table->dateTime('access_expires_at');
            $table->dateTime('refresh_expires_at')->nullable();
            $table->string('device_id')->nullable();
            $table->timestamps();
        });

        Schema::create('admin_users', function (Blueprint $table) {
            $table->id();
            $table->string('admin_uid')->unique();
            $table->timestamps();
        });

        Schema::create('movie', function (Blueprint $table) {
            $table->increments('num');
            $table->timestamp('updated_at')->nullable();
            $table->string('id')->unique();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('director')->nullable();
            $table->string('duration')->nullable();
            $table->string('cover_img')->nullable();
            $table->string('poster')->nullable();
            $table->text('hero_img')->nullable();
            $table->text('title_img')->nullable();
            $table->date('create_date')->nullable();
            $table->string('genre')->nullable();
            $table->text('url')->nullable();
            $table->text('dash_url')->nullable();
            $table->text('hls_url')->nullable();
            $table->text('subtitle')->nullable();
            $table->date('release_on')->nullable();
            $table->string('status')->nullable();
            $table->boolean('isEnable')->default(true);
            $table->boolean('isMizo')->default(true);
            $table->boolean('isAgeRestricted')->default(false);
            $table->boolean('isChildMode')->default(false);
            $table->boolean('isSeason')->default(false);
        });

        Schema::create('movie_catalog_revisions', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision');
        });
        DB::table('movie_catalog_revisions')->insert(['id' => 1, 'revision' => 1]);

        Schema::create('trailers', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('movie_id')->index();
            $table->text('url');
            $table->timestamps();
        });

        DB::table('session_tokens')->insert([
            'user_id' => 'admin-user',
            'access_token' => SessionTokenModel::digest('admin-access-token'),
            'access_expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('admin_users')->insert([
            'admin_uid' => 'admin-user',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_admin_search_finds_draft_movies_by_director(): void
    {
        DB::table('movie')->insert([
            'id' => 'draft-movie',
            'title' => 'Hidden Catalogue Entry',
            'description' => 'Not visible in the public catalogue.',
            'director' => 'Jane Searchable',
            'duration' => '95',
            'genre' => 'Drama',
            'status' => 'Draft',
            'isSeason' => false,
        ]);

        $response = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/search?q=Searchable');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.data.0.id', 'draft-movie')
            ->assertJsonPath('data.data.0.title', 'Hidden Catalogue Entry');
    }

    public function test_admin_search_accepts_a_single_character_query(): void
    {
        DB::table('movie')->insert([
            'id' => 'x-movie',
            'title' => 'X',
            'status' => 'Published',
            'isSeason' => false,
        ]);

        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/search?q=X')
            ->assertOk()
            ->assertJsonPath('data.count', 1);
    }

    public function test_legacy_search_uses_full_catalogue_for_authenticated_admin(): void
    {
        config(['app.api_key' => 'test-api-key']);

        DB::table('movie')->insert([
            'id' => 'supernatural-draft',
            'title' => 'Supernatural',
            'status' => 'Draft',
            'isSeason' => true,
        ]);

        $this->withHeaders([
            ...$this->adminHeaders(),
            'X-Api-Key' => 'test-api-key',
        ])->getJson('/api/search?q=superna')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.id', 'supernatural-draft');
    }

    public function test_v4_public_search_keeps_customer_list_contract_for_authenticated_admin(): void
    {
        DB::table('movie')->insert([
            'id' => 'supernatural-v4-draft',
            'title' => 'Supernatural Legacy',
            'status' => 'Draft',
            'isSeason' => true,
        ]);

        DB::table('movie')->insert([
            'id' => 'supernatural-v4-published',
            'title' => 'Supernatural Published',
            'status' => 'Published',
            'isEnable' => true,
            'isMizo' => true,
            'isAgeRestricted' => false,
            'isSeason' => true,
        ]);

        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/catalog/items/search?q=superna')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'supernatural-v4-published');
    }

    public function test_admin_movie_search_paginates_results(): void
    {
        foreach (['Alpha One', 'Alpha Three', 'Alpha Two'] as $index => $title) {
            DB::table('movie')->insert([
                'id' => 'alpha-'.$index,
                'title' => $title,
                'status' => 'Published',
                'isSeason' => false,
            ]);
        }

        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/search?q=Alpha&per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('data.count', 3)
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonCount(1, 'data.data');
    }

    public function test_admin_can_load_a_movie_for_editing(): void
    {
        DB::table('movie')->insert([
            'id' => 'editable-movie',
            'title' => 'Editable Movie',
            'director' => 'Admin Director',
            'status' => 'Draft',
            'isSeason' => false,
        ]);

        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/editable-movie')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', 'editable-movie')
            ->assertJsonPath('data.title', 'Editable Movie');
    }

    public function test_admin_movie_links_are_decrypted_for_editing(): void
    {
        $url = 'https://cdn.zostream.in/Normal/Test/movie.mpd';
        $key = hash(
            'sha256',
            'd4c6198dabafb243b0d043a3c33a9fe171f81605158c267c7dfe5f66df29559a',
            true
        );
        $iv = random_bytes(16);
        $encrypted = base64_encode($iv.openssl_encrypt($url, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv));

        DB::table('movie')->insert([
            'id' => 'encrypted-link-movie',
            'title' => 'Encrypted Link Movie',
            'url' => $encrypted,
            'dash_url' => $encrypted,
            'status' => 'Published',
            'isSeason' => false,
        ]);

        DB::table('trailers')->insert([
            ['movie_id' => 1, 'url' => $encrypted],
            ['movie_id' => 1, 'url' => 'https://cdn.zostream.in/trailers/second.m3u8'],
        ]);

        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/encrypted-link-movie/links?type=movie')
            ->assertOk()
            ->assertJsonPath('data.links.url', $url)
            ->assertJsonPath('data.links.dash_url', $url)
            ->assertJsonPath('data.links.trailer', $url)
            ->assertJsonPath('data.links.trailers', [$url, 'https://cdn.zostream.in/trailers/second.m3u8']);
    }

    public function test_movie_without_trailers_can_load_links_for_editing(): void
    {
        DB::table('movie')->insert([
            'id' => 'no-trailer-movie',
            'title' => 'No Trailer Movie',
            'url' => 'https://cdn.zostream.in/movies/video.mpd',
            'status' => 'Draft',
        ]);

        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/no-trailer-movie/links?type=movie')
            ->assertOk()
            ->assertJsonPath('data.links.url', 'https://cdn.zostream.in/movies/video.mpd');
    }

    public function test_movie_without_playback_or_trailer_links_returns_not_found(): void
    {
        DB::table('movie')->insert([
            'id' => 'no-links-movie',
            'title' => 'No Links Movie',
            'status' => 'Draft',
        ]);

        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/no-links-movie/links?type=movie')
            ->assertNotFound();
    }

    public function test_admin_can_add_a_trailer_without_changing_other_movie_fields(): void
    {
        DB::table('movie')->insert([
            'id' => 'trailer-movie',
            'title' => 'Trailer Movie',
            'description' => 'Keep this description unchanged.',
            'status' => 'Draft',
            'isSeason' => false,
        ]);

        $trailer = 'https://cdn.zostream.in/trailers/trailer-movie.m3u8';

        $this->withHeaders($this->adminHeaders())
            ->putJson('/api/v4/admin/catalog/items/trailer-movie/trailer', [
                'trailer' => $trailer,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.data.movie_id', 'trailer-movie')
            ->assertJsonPath('data.data.trailer', $trailer);

        $this->assertDatabaseHas('movie', [
            'id' => 'trailer-movie',
            'title' => 'Trailer Movie',
            'description' => 'Keep this description unchanged.',
            'status' => 'Draft',
        ]);
        $this->assertDatabaseHas('trailers', [
            'movie_id' => 1,
            'url' => $trailer,
        ]);

        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/trailer-movie?type=movie')
            ->assertOk()
            ->assertJsonPath('data.trailer', $trailer);
    }

    public function test_admin_trailer_endpoint_rejects_an_unknown_movie(): void
    {
        $this->withHeaders($this->adminHeaders())
            ->putJson('/api/v4/admin/catalog/items/missing-movie/trailer', [
                'trailer' => 'https://cdn.zostream.in/trailers/missing.m3u8',
            ])
            ->assertNotFound();
    }

    public function test_movie_artwork_uploads_are_optimized_on_create_and_update(): void
    {
        Storage::fake('r2');
        config(['filesystems.disks.r2.url' => 'https://images.example.test']);

        $files = fn () => [
            'poster' => UploadedFile::fake()->image('poster.jpg', 800, 1200),
            'cover_img' => UploadedFile::fake()->image('cover.jpg', 1600, 900),
            'hero_img' => UploadedFile::fake()->image('hero.png', 1920, 1080),
            'title_img' => UploadedFile::fake()->image('title.png', 1000, 300),
        ];
        $this->withHeaders($this->adminHeaders())->post('/api/v4/admin/catalog/items', [
            'title' => 'Artwork movie', 'duration' => '90', 'status' => 'Draft', ...$files(),
        ])->assertCreated();

        $movie = DB::table('movie')->first();
        $originalHero = $movie->hero_img;
        foreach (['poster', 'cover_img', 'hero_img', 'title_img'] as $field) {
            $path = str_replace('https://images.example.test/', '', $movie->$field);
            Storage::disk('r2')->assertExists($path);
            $contents = Storage::disk('r2')->get($path);
            $this->assertStringEndsWith('.webp', $path);
            $this->assertSame('WEBP', substr($contents, 8, 4));
            $this->assertLessThanOrEqual(500 * 1024, strlen($contents));
        }
        $this->withHeaders($this->adminHeaders())->post('/api/v4/admin/catalog/items/'.$movie->id, [
            '_method' => 'PUT', 'duration' => '90', ...$files(),
        ])->assertOk();
        $updated = DB::table('movie')->first();
        $this->assertNotSame($originalHero, $updated->hero_img);
        $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v4/admin/catalog/items/'.$movie->id)
            ->assertOk()->assertJsonPath('data.hero_img', $updated->hero_img)
            ->assertJsonPath('data.title_img', $updated->title_img);

        $this->withHeaders($this->adminHeaders())->putJson('/api/v4/admin/catalog/items/'.$movie->id, [
            'hero_img' => 'https://images.example.test/custom-hero.webp',
            'title_img' => 'https://images.example.test/custom-title.webp',
        ])->assertOk();
        $this->assertDatabaseHas('movie', [
            'id' => $movie->id,
            'hero_img' => 'https://images.example.test/custom-hero.webp',
            'title_img' => 'https://images.example.test/custom-title.webp',
        ]);
    }

    public function test_hero_and_title_uploads_reject_non_images_and_files_over_10_mb(): void
    {
        foreach (['hero_img', 'title_img'] as $field) {
            foreach ([UploadedFile::fake()->create('bad.txt', 1, 'text/plain'),
                UploadedFile::fake()->image('large.png')->size(10241)] as $file) {
                $this->withHeaders([...$this->adminHeaders(), 'Accept' => 'application/json'])
                    ->post('/api/v4/admin/catalog/items', ['title' => 'Invalid artwork', $field => $file])
                    ->assertUnprocessable()->assertJsonValidationErrors($field, 'error.details');
            }
        }
    }


    public function test_lookup_search_pages_without_a_total_count_or_large_description_payload(): void
    {
        foreach (['One', 'Two'] as $index => $title) DB::table('movie')->insert(['id' => 'lookup-'.$index, 'title' => 'Lookup '.$title, 'description' => 'Large description', 'status' => 'Draft', 'isSeason' => false]);
        DB::enableQueryLog(); DB::flushQueryLog();
        $this->withHeaders($this->adminHeaders())->getJson('/api/v4/admin/catalog/items/search?q=Lookup&lookup=1&per_page=1')
            ->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.pagination.has_more', true)->assertJsonMissingPath('data.data.0.description')->assertJsonMissingPath('data.count');
        $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($query) => str_contains(strtolower($query['query']), 'count(*)')));
        DB::disableQueryLog();
    }

    public function test_unrelated_updates_and_unchanged_empty_duration_do_not_fetch_external_manifests(): void
    {
        Http::fake();
        DB::table('movie')->insert(['id' => 'no-probe', 'title' => 'No probe', 'status' => 'Draft', 'isSeason' => false, 'url' => 'https://cdn.example.com/source.mpd', 'duration' => null]);
        $this->withHeaders($this->adminHeaders())->putJson('/api/v4/admin/catalog/items/no-probe', ['title' => 'New title'])->assertOk();
        $this->putJson('/api/v4/admin/catalog/items/no-probe', ['title' => 'Another title', 'url' => 'https://cdn.example.com/source.mpd', 'duration' => ''])->assertOk();
        DB::table('movie')->where('id', 'no-probe')->update(['duration' => '95']);
        $this->putJson('/api/v4/admin/catalog/items/no-probe', ['title' => 'Metadata only'])->assertOk();
        $this->assertSame('95', DB::table('movie')->where('id', 'no-probe')->value('duration'));
        Http::assertNothingSent();
    }

    public function test_changed_playback_source_still_extracts_duration_once(): void
    {
        Http::fake(['https://cdn.example.com/new.mpd' => Http::response('<MPD mediaPresentationDuration="PT1H12M" />')]);
        DB::table('movie')->insert(['id' => 'new-source', 'title' => 'New source', 'status' => 'Draft', 'isSeason' => false, 'url' => 'https://cdn.example.com/old.mpd']);
        $this->withHeaders($this->adminHeaders())->putJson('/api/v4/admin/catalog/items/new-source', ['url' => 'https://cdn.example.com/new.mpd', 'duration' => ''])->assertOk();
        $this->assertSame('1h 12m', DB::table('movie')->where('id', 'new-source')->value('duration'));
        Http::assertSentCount(1);
    }

    private function adminHeaders(): array
    {
        return [
            'Authorization' => 'Bearer admin-access-token',
            'X-Client-Platform' => 'admin',
            'X-Client-Version' => 'test',
            'X-Device-Type' => 'browser',
        ];
    }
}
