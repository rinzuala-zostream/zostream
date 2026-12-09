<?php

namespace Tests\Feature;

use App\Models\New\Devices;
use App\Services\SessionRevocationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RoomChatRemovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('session_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('device_id');
            $table->string('revocation_state')->nullable();
            $table->boolean('chat_access_issued')->default(false);
        });
    }

    public function test_removal_drops_only_chat_schema_and_jobs_and_never_reactivates_revoked_sessions(): void
    {
        Schema::create('chat_session_revocation_outbox', fn (Blueprint $table) => $table->id());
        DB::table('session_tokens')->insert([
            ['user_id' => 'alice', 'device_id' => 'one', 'revocation_state' => null],
            ['user_id' => 'alice', 'device_id' => 'two', 'revocation_state' => 'revoking'],
            ['user_id' => 'bob', 'device_id' => 'three', 'revocation_state' => 'revoked'],
        ]);
        foreach (['jobs', 'failed_jobs'] as $table) {
            Schema::create($table, function (Blueprint $schema) { $schema->id(); $schema->text('payload'); });
            foreach (['DeliverChatPush', 'PromoteChatPublication', 'ProcessChatSessionRevocations', 'SendBirthdayNotification'] as $job) {
                DB::table($table)->insert(['payload' => json_encode(['displayName' => 'App\\Jobs\\'.$job])]);
            }
        }
        $migration = require database_path('migrations/2026_12_07_000002_remove_room_chat.php');
        $migration->up();
        $migration->up(); // Safe to retry after partial DDL completion.
        $this->assertFalse(Schema::hasTable('chat_session_revocation_outbox'));
        $this->assertFalse(Schema::hasColumn('session_tokens', 'chat_access_issued'));
        $this->assertSame(['one'], DB::table('session_tokens')->pluck('device_id')->all());
        foreach (['jobs', 'failed_jobs'] as $table) {
            $this->assertSame(1, DB::table($table)->count());
            $this->assertStringContainsString('SendBirthdayNotification', DB::table($table)->value('payload'));
        }
    }

    public function test_device_revocation_preserves_other_accounts_and_devices_without_firebase(): void
    {
        DB::table('session_tokens')->insert([
            ['user_id' => 'alice', 'device_id' => 'one'],
            ['user_id' => 'alice', 'device_id' => 'two'],
            ['user_id' => 'bob', 'device_id' => 'one'],
        ]);
        $device = new Devices;
        $device->user_id = 'alice';
        $device->device_token = 'one';
        $service = new SessionRevocationService;
        $this->assertSame(1, $service->revokeDevice($device));
        $this->assertSame(2, DB::table('session_tokens')->count());
        $this->assertSame(1, $service->revokeAccount('alice'));
        $this->assertSame('bob', DB::table('session_tokens')->value('user_id'));
    }

    public function test_room_chat_endpoints_and_firebase_grants_are_absent(): void
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            $this->assertFalse(str_starts_with($route->uri(), 'api/v2/chat'));
        }
        $rules = json_decode(file_get_contents(base_path('Library/firebase/database.rules.json')), true)['rules'];
        $this->assertArrayNotHasKey('chat_v1', $rules);
        $this->assertFalse($rules['.read']);
        $this->assertFalse($rules['.write']);
        $this->assertArrayHasKey('qr_sessions', $rules);
        $this->assertArrayHasKey('official_client_configs', $rules);
    }
}
