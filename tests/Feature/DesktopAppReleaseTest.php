<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V4\DesktopReleaseUploadController;
use App\Http\Controllers\New\AppUpdateController;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DesktopAppReleaseTest extends TestCase
{
    private function controller(array &$values, ?object $activity = null): AppUpdateController
    {
        $controller = (new \ReflectionClass(AppUpdateController::class))->newInstanceWithoutConstructor();
        $database = Mockery::mock();
        $database->shouldReceive('getReference')->andReturnUsing(function ($key) use (&$values, $activity) {
            $reference = Mockery::mock();
            $reference->shouldReceive('getValue')->andReturnUsing(function () use (&$values, $key, $activity) {
                if ($activity !== null) {
                    $activity->reads++;
                }

                return $values[$key] ?? null;
            });
            $reference->shouldReceive('update')->andReturnUsing(function ($data) use (&$values, $key, $activity) {
                if ($activity !== null) {
                    $activity->writes++;
                }
                $values[$key] = array_merge($values[$key] ?? [], $data);
            });

            return $reference;
        });
        (new \ReflectionProperty(AppUpdateController::class, 'database'))->setValue($controller, $database);

        return $controller;
    }

    public function test_public_reads_reuse_cache_without_initializing_firebase_and_expire(): void
    {
        Cache::flush();
        $values = ['ios_update' => ['v_code' => 10, 'force' => true]];
        $activity = (object) ['reads' => 0, 'writes' => 0];
        $controller = $this->controller($values, $activity);
        $this->assertSame(10, $controller->show('ios_update')->getData(true)['data']['v_code']);
        $values['ios_update']['v_code'] = 11;
        config(['firebase.credentials' => '/missing/credentials.json']);
        $this->assertSame(10, (new AppUpdateController)->show('ios_update')->getData(true)['data']['v_code']);
        $this->assertSame(1, $activity->reads);
        $this->travel(16)->seconds();
        $this->assertSame(11, $controller->show('ios_update')->getData(true)['data']['v_code']);
        $this->assertSame(2, $activity->reads);
        config(['firebase.database_url' => 'https://another-database.example.test']);
        $values['ios_update']['v_code'] = 12;
        $this->assertSame(12, $controller->show('ios_update')->getData(true)['data']['v_code']);
        $this->assertSame(3, $activity->reads);
        $this->travelBack();
    }

    public function test_admin_save_replaces_warm_release_cache_immediately(): void
    {
        Cache::flush();
        $values = ['ios_update' => ['v_code' => 1, 'force' => false]];
        $activity = (object) ['reads' => 0, 'writes' => 0];
        $controller = $this->controller($values, $activity);
        $this->assertFalse($controller->show('ios_update')->getData(true)['data']['force']);
        $response = $controller->update(Request::create('/', 'PUT', [
            'v_code' => 2, 'force' => true, 'enabled' => false, 'url' => 'https://example.test/update',
        ]), 'ios_update');
        $this->assertSame(200, $response->getStatusCode());
        $fresh = (new AppUpdateController)->show('ios_update')->getData(true)['data'];
        $this->assertTrue($fresh['force']);
        $this->assertFalse($fresh['enabled']);
        $this->assertSame(2, $fresh['v_code']);
        $this->assertSame(2, $activity->reads);
        $this->assertSame(1, $activity->writes);
    }

    public function test_missing_release_is_negative_cached_without_creating_it(): void
    {
        Cache::flush();
        $values = [];
        $activity = (object) ['reads' => 0, 'writes' => 0];
        $controller = $this->controller($values, $activity);
        $this->assertSame(404, $controller->show('ios_update')->getStatusCode());
        $this->assertSame(404, $controller->show('ios_update')->getStatusCode());
        $this->assertSame(1, $activity->reads);
        $this->assertSame([], $values);
        $values['ios_update'] = ['v_code' => 1];
        $this->travel(6)->seconds();
        $this->assertSame(200, $controller->show('ios_update')->getStatusCode());
        $this->assertSame(2, $activity->reads);
        $this->travelBack();
    }

    public function test_firebase_failure_has_short_cooldown_and_recovers(): void
    {
        Cache::flush();
        $reference = Mockery::mock();
        $reference->shouldReceive('getValue')->once()->andThrow(new \RuntimeException('Firebase unavailable'));
        $database = Mockery::mock();
        $database->shouldReceive('getReference')->once()->with('ios_update')->andReturn($reference);
        $controller = new AppUpdateController;
        (new \ReflectionProperty(AppUpdateController::class, 'database'))->setValue($controller, $database);
        $this->assertSame(500, $controller->show('ios_update')->getStatusCode());
        $this->assertSame(500, $controller->show('ios_update')->getStatusCode());
        $this->travel(4)->seconds();
        $values = ['ios_update' => ['v_code' => 1]];
        $this->assertSame(200, $this->controller($values)->show('ios_update')->getStatusCode());
        $this->travelBack();
    }

    public function test_cache_outage_preserves_firebase_read_and_save_without_duplicate_write(): void
    {
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('Cache unavailable'));
        Cache::shouldReceive('lock')->andThrow(new \RuntimeException('Cache unavailable'));
        Cache::shouldReceive('put')->andThrow(new \RuntimeException('Cache unavailable'));
        $values = ['ios_update' => ['v_code' => 1, 'force' => false]];
        $activity = (object) ['reads' => 0, 'writes' => 0];
        $controller = $this->controller($values, $activity);
        $this->assertSame(200, $controller->show('ios_update')->getStatusCode());
        $this->assertSame(200, $controller->update(Request::create('/', 'PUT', [
            'v_code' => 2, 'force' => true,
        ]), 'ios_update')->getStatusCode());
        $this->assertSame(2, $activity->reads);
        $this->assertSame(1, $activity->writes);
        $this->assertSame(2, $values['ios_update']['v_code']);
    }

    public function test_cold_reader_rechecks_cache_after_acquiring_lock(): void
    {
        Cache::shouldReceive('get')->twice()->andReturn(null, ['value' => ['v_code' => 2]]);
        $lock = Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->once()->andReturnUsing(fn ($seconds, $callback) => $callback());
        Cache::shouldReceive('lock')->once()->andReturn($lock);
        config(['firebase.credentials' => '/missing/credentials.json']);
        $response = (new AppUpdateController)->show('ios_update');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, $response->getData(true)['data']['v_code']);
    }

    public function test_release_index_and_individual_reads_share_only_allowed_platform_values(): void
    {
        Cache::flush();
        $values = ['ios_update' => ['v_code' => 7], 'unrelated' => ['private' => 'not-a-release']];
        $activity = (object) ['reads' => 0, 'writes' => 0];
        $controller = $this->controller($values, $activity);
        $first = $controller->index()->getData(true);
        $this->assertSame(['ios_update'], array_keys($first['data']));
        $this->assertSame(7, $activity->reads);
        $this->assertSame($first, (new AppUpdateController)->index()->getData(true));
        $this->assertSame(7, (new AppUpdateController)->show('ios_update')->getData(true)['data']['v_code']);
        $this->assertSame(7, $activity->reads);
        $this->assertSame(0, $activity->writes);
    }

    public function test_busy_release_does_not_start_a_second_remote_fetch(): void
    {
        Cache::shouldReceive('get')->once()->andReturnNull();
        $lock = Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->once()->andThrow(new \Illuminate\Contracts\Cache\LockTimeoutException);
        Cache::shouldReceive('lock')->once()->andReturn($lock);
        $database = Mockery::mock();
        $database->shouldNotReceive('getReference');
        $controller = new AppUpdateController;
        (new \ReflectionProperty(AppUpdateController::class, 'database'))->setValue($controller, $database);
        $this->assertSame(500, $controller->show('ios_update')->getStatusCode());
    }

    public function test_lock_release_failure_does_not_repeat_a_successful_firebase_write(): void
    {
        $lock = Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->once()->andReturnUsing(function ($seconds, $callback) {
            $callback();
            throw new \RuntimeException('Cache lock release failed');
        });
        Cache::shouldReceive('lock')->once()->andReturn($lock);
        Cache::shouldReceive('put')->once()->andReturnTrue();
        $values = [];
        $activity = (object) ['reads' => 0, 'writes' => 0];
        $response = $this->controller($values, $activity)->update(Request::create('/', 'PUT', [
            'v_code' => 2, 'force' => false,
        ]), 'ios_update');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $activity->writes);
        $this->assertSame(1, $activity->reads);
        $this->assertSame(2, $values['ios_update']['v_code']);
    }

    public static function platforms(): array
    {
        return [
            ['update', 'v_code', 101], ['ios_update', 'v_code', 102],
            ['tv_update', 'v', 103], ['lg_tv_update', 'version', '2.0'],
            ['sam_tv_update', 'version', '2.1'],
            ['windows_update', 'version', '0.2.0'], ['macos_update', 'version', '0.2.0-beta.1'],
        ];
    }

    #[DataProvider('platforms')]
    public function test_release_save_and_read_preserves_platform_contract(string $platform, string $field, int|string $version): void
    {
        $values = ['unrelated' => ['version' => 'keep-me']];
        $controller = $this->controller($values);
        $response = $controller->update(Request::create('/', 'PUT', [
            $field => $version, 'url' => 'https://downloads.example.test/zostream', 'force' => true, 'enabled' => false,
        ]), $platform);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($version, $values[$platform][$field]);
        $stored = $controller->show($platform)->getData(true)['data'];
        $this->assertSame($platform, $stored['platform']);
        $this->assertSame($version, $stored['version']);
        $this->assertFalse($stored['enabled']);
        $this->assertTrue($stored['force']);
        $this->assertSame(['version' => 'keep-me'], $values['unrelated']);
    }

    public function test_new_desktop_configuration_is_not_created_by_reading_it(): void
    {
        $values = ['tv_update' => ['v' => 42]];
        $controller = $this->controller($values);
        $this->assertSame(404, $controller->show('windows_update')->getStatusCode());
        $this->assertSame(['tv_update' => ['v' => 42]], $values);
    }

    public function test_uploaded_installer_url_is_published_only_when_the_release_is_saved(): void
    {
        config(['filesystems.disks.r2.url' => 'https://downloads.example.test']);
        Storage::fake('r2', ['url' => 'https://downloads.example.test']);
        $values = [];
        $controller = $this->controller($values);
        $response = (new DesktopReleaseUploadController)(Request::create('/', 'POST', [], [], [
            'file' => UploadedFile::fake()->create('ZoStream.dmg', 10),
        ]), 'macos_update');
        $this->assertSame(201, $response->getStatusCode());
        $url = $response->getData(true)['data']['url'];
        $this->assertSame([], $values);
        $saved = $controller->update(Request::create('/', 'PUT', [
            'version' => '1.2.3', 'url' => $url, 'force' => true, 'enabled' => true,
        ]), 'macos_update');
        $this->assertSame(200, $saved->getStatusCode());
        $this->assertSame($url, $controller->show('macos_update')->getData(true)['data']['url']);
        $this->assertArrayNotHasKey('windows_update', $values);
    }

    public function test_desktop_versions_and_forced_download_urls_are_validated_before_writing(): void
    {
        $values = [];
        $controller = $this->controller($values);
        foreach ([['version' => 'nonsense', 'url' => 'https://example.test/app'], ['version' => '0.2.0', 'url' => ''], ['version' => '0.2.0', 'url' => 'javascript:alert(1)']] as $input) {
            $response = $controller->update(Request::create('/', 'PUT', $input + ['force' => true]), 'macos_update');
            $this->assertSame(422, $response->getStatusCode());
        }
        $this->assertSame([], $values);
    }
}
