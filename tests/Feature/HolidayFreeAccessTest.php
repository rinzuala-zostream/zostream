<?php

namespace Tests\Feature;

use App\Http\Middleware\HolidayFreeCatalog;
use App\Models\MovieModel;
use App\Models\New\Episode;
use App\Models\New\Season;
use App\Services\HolidayFreeAccess;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HolidayFreeAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['playback.holiday_free_enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[DataProvider('boundaries')]
    public function test_offer_uses_fixed_ist_boundaries(string $time, bool $active): void
    {
        Carbon::setTestNow(Carbon::parse($time));
        $this->assertSame($active, app(HolidayFreeAccess::class)->active());
    }

    public static function boundaries(): array
    {
        return [
            ['2026-12-24T18:29:59Z', false],
            ['2026-12-24T18:30:00Z', true],
            ['2026-12-31T18:29:59Z', true],
            ['2026-12-31T18:30:00Z', false],
            ['2027-12-25T00:00:00+05:30', false],
        ];
    }

    public function test_projection_preserves_ppv_and_original_cached_data_and_expires(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00 Asia/Kolkata');
        $original = [
            ['id' => 'premium', 'isPremium' => true, 'isPayPerView' => false],
            ['id' => 'rental', 'isPremium' => true, 'isPayPerView' => true],
            ['id' => 'recommendation', 'premium' => true, 'ppv' => false],
            ['id' => 'rental-card', 'premium' => true, 'ppv' => true],
            ['id' => 'legacy-rental', 'isPremium' => true, 'isPPV' => true],
        ];
        $access = app(HolidayFreeAccess::class);
        $projected = $access->project($original);
        $this->assertFalse($projected[0]['isPremium']);
        $this->assertSame($original[1], $projected[1]);
        $this->assertFalse($projected[2]['premium']);
        $this->assertSame($original[3], $projected[3]);
        $this->assertSame($original[4], $projected[4]);
        $this->assertTrue($original[0]['isPremium']);

        Carbon::setTestNow('2027-01-01 00:00:00 Asia/Kolkata');
        $this->assertSame($original, $access->project($original));
        Carbon::setTestNow('2026-12-26 12:00:00 Asia/Kolkata');
        config(['playback.holiday_free_enabled' => false]);
        $this->assertSame($original, $access->project($original));
    }

    public function test_episode_and_season_ppv_exclusions_match_playback_without_writing_flags(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00 Asia/Kolkata');
        Schema::create('seasons', function (Blueprint $table): void {
            $table->increments('num');
            $table->string('id');
            $table->boolean('isPayPerView');
        });
        DB::table('seasons')->insert([
            ['id' => 'standard', 'isPayPerView' => false],
            ['id' => 'rental', 'isPayPerView' => true],
        ]);
        $access = app(HolidayFreeAccess::class);
        foreach (['standard' => false, 'rental' => true, 'orphan' => true] as $id => $remainsPremium) {
            $episode = new Episode(['id' => 'episode', 'season_id' => $id, 'isPremium' => true, 'isPayPerView' => false, 'status' => 'Published', 'is_active' => true]);
            $this->assertSame(! $remainsPremium, $access->allows($episode));
            $this->assertSame($remainsPremium, $access->project([$episode->toArray()])[0]['isPremium']);
            $this->assertTrue($episode->isPremium);
        }
        $this->assertFalse($access->allows(new MovieModel(['isPremium' => true, 'status' => 'Draft', 'isEnable' => true])));
        $this->assertFalse($access->allows(new MovieModel(['isPremium' => true, 'status' => 'Published', 'isEnable' => false])));
        $episode = new Episode(['isPremium' => true, 'isPayPerView' => true]);
        $episode->setRelation('season', new Season(['isPayPerView' => false]));
        $this->assertFalse($access->allows($episode));
        $this->assertTrue($access->allows(new MovieModel(['isPremium' => true, 'isPayPerView' => false, 'status' => 'Published', 'isEnable' => true])));
        $this->assertFalse($access->allows(new MovieModel(['isPremium' => true, 'isPayPerView' => true])));
    }

    #[DataProvider('responseRoutes')]
    public function test_only_public_catalog_read_responses_are_projected(string $path, string $action, string $method, bool $free): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00 Asia/Kolkata');
        $request = Request::create($path, $method);
        $route = new Route([$method], $path, ['uses' => $action, 'controller' => $action]);
        $request->setRouteResolver(fn () => $route);
        $payload = ['movie' => ['id' => 'movie', 'isPremium' => true, 'isPayPerView' => false]];
        $response = app(HolidayFreeCatalog::class)->handle($request, fn () => response()->json($payload));
        $this->assertSame(! $free, $response->getData(true)['movie']['isPremium']);
        if ($free) {
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_api_middleware_projects_cached_catalog_without_changing_the_source(): void
    {
        Carbon::setTestNow('2026-12-31 23:59:59 Asia/Kolkata');
        $cached = ['id' => 'movie', 'isPremium' => true, 'isPayPerView' => false];
        $movies = \Mockery::mock(\App\Http\Controllers\New\MovieController::class);
        $movies->shouldReceive('getMovies')->twice()->andReturnUsing(fn () => response()->json($cached));
        $this->app->instance(\App\Http\Controllers\New\MovieController::class, $movies);
        $this->getJson('/api/v3.0/movies/home')->assertOk()->assertJsonPath('isPremium', false);
        Carbon::setTestNow('2027-01-01 00:00:00 Asia/Kolkata');
        $this->getJson('/api/v3.0/movies/home')->assertOk()->assertJsonPath('isPremium', true);
        $this->assertTrue($cached['isPremium']);
    }

    public function test_v4_envelope_preserves_link_redaction_and_admin_client_flags(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00 Asia/Kolkata');
        $movies = \Mockery::mock(\App\Http\Controllers\New\MovieController::class);
        $movies->shouldReceive('getById')->twice()->andReturnUsing(fn () => response()->json([
            'id' => 'movie', 'status' => 'Published', 'isEnable' => true,
            'isPremium' => true, 'isPayPerView' => false,
            'url' => 'https://media.example.test/paid.mpd',
        ]));
        $this->app->instance(\App\Http\Controllers\New\MovieController::class, $movies);
        $this->getJson('/api/v4/catalog/items/movie')
            ->assertOk()->assertJsonPath('data.isPremium', false)->assertJsonMissingPath('data.url');
        $this->getJson('/api/v4/catalog/items/movie', ['X-Client-Platform' => 'admin'])
            ->assertOk()->assertJsonPath('data.isPremium', true)->assertJsonMissingPath('data.url');
    }

    public function test_promotion_does_not_remove_playback_authentication(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00 Asia/Kolkata');
        $this->postJson('/api/v4/playback/sessions', [
            'movie_id' => 'movie', 'type' => 'movie', 'user_id' => 'forged-user',
        ])->assertUnauthorized();
        $this->postJson('/api/v3.0/stream/start', [
            'movie_id' => 'movie', 'type' => 'movie', 'user_id' => 'forged-user',
        ])->assertUnauthorized();
    }

    public static function responseRoutes(): array
    {
        $movie = 'App\\Http\\Controllers\\New\\MovieController';

        return [
            ['/api/v3.0/movies/home', $movie.'@getMovies', 'GET', true],
            ['/api/v4/catalog/items/a/details', 'App\\Http\\Controllers\\Api\\V4\\CatalogController@details', 'GET', true],
            ['/api/v4/recommendations/home', 'App\\Http\\Controllers\\Api\\V4\\HomeRecommendationController@home', 'GET', true],
            ['/api/v4/admin/catalog/items/a', $movie.'@getById', 'GET', false],
            ['/api/v3.0/movies', $movie.'@index', 'GET', false],
            ['/api/v3.0/movies/a', $movie.'@update', 'PUT', false],
            ['/api/v3.0/payments', 'App\\Http\\Controllers\\New\\PaymentController@processUserPayments', 'GET', false],
        ];
    }
}
