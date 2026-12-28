<?php

namespace Tests\Feature;

use App\Http\Controllers\TokenController;
use App\Http\Middleware\V4ResponseEnvelope;
use App\Models\SessionTokenModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TokenRefreshRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32))]);
        Schema::create('admin_users', function (Blueprint $table) {
            $table->id();
            $table->string('admin_uid');
        });
        Schema::create('user', function (Blueprint $table) {
            $table->increments('num');
            $table->string('uid');
            $table->string('auth_phone')->nullable();
        });
        Schema::create('session_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('access_token');
            $table->string('refresh_token');
            $table->dateTime('access_expires_at');
            $table->dateTime('refresh_expires_at');
            $table->string('revocation_state')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_28_000001_add_session_refresh_recovery.php'))->up();
    }

    private function createTokenSession(bool $legacy = false): SessionTokenModel
    {
        return SessionTokenModel::create([
            'user_id' => 'customer',
            'access_token' => SessionTokenModel::digest('old-access'),
            'refresh_token' => $legacy ? 'old-refresh' : SessionTokenModel::digest('old-refresh'),
            'access_expires_at' => now()->subMinute(),
            'refresh_expires_at' => now()->addDays(10),
        ]);
    }

    private function refresh(string $token = 'old-refresh', string $device = '')
    {
        $request = Request::create('/api/v4/auth/tokens/refresh', 'POST', ['refresh_token' => $token]);
        if ($device !== '') {
            $request->headers->set('Device-Token', $device);
        }

        return app(TokenController::class)->refresh($request);
    }

    public function test_lost_response_retries_replay_the_committed_pair_without_extending_lifetimes(): void
    {
        $record = $this->createTokenSession();
        $first = $this->refresh();
        $pair = $first->getData(true);
        $this->travel(30)->seconds();
        $retry = $this->refresh();
        $this->assertSame(200, $retry->getStatusCode());
        $this->assertSame($pair, $retry->getData(true));
        $this->assertSame('no-store, private', $retry->headers->get('Cache-Control'));
        $this->assertSame(SessionTokenModel::digest($pair['refresh_token']), $record->fresh()->refresh_token);
        $this->assertSame(1, SessionTokenModel::count());
        $this->assertNull(SessionTokenModel::findByAccessToken('old-access'));
        $this->assertNotNull(SessionTokenModel::findByAccessToken($pair['access_token']));
        $stored = DB::table('session_tokens')->value('refresh_recovery');
        $this->assertStringNotContainsString($pair['access_token'], $stored);
        $this->assertStringNotContainsString($pair['refresh_token'], $stored);
        $this->assertArrayNotHasKey('refresh_recovery', $record->fresh()->toArray());
    }

    public function test_legacy_clients_can_refresh_without_new_fields_or_headers(): void
    {
        $this->createTokenSession(legacy: true);
        $this->assertSame(200, $this->refresh()->getStatusCode());
        $this->assertSame(200, $this->refresh()->getStatusCode());
    }

    public function test_previous_token_is_rejected_at_recovery_deadline(): void
    {
        $this->createTokenSession();
        $pair = $this->refresh()->getData(true);
        $this->travel(120)->seconds();
        $this->assertSame(403, $this->refresh()->getStatusCode());
        $this->assertSame(200, $this->refresh($pair['refresh_token'])->getStatusCode());
    }

    public function test_next_rotation_invalidates_the_older_recovery_pair(): void
    {
        $this->createTokenSession();
        $first = $this->refresh()->getData(true);
        $second = $this->refresh($first['refresh_token'])->getData(true);
        $this->assertNotSame($first['refresh_token'], $second['refresh_token']);
        $this->assertSame(403, $this->refresh()->getStatusCode());
        $this->assertSame($second, $this->refresh($first['refresh_token'])->getData(true));
    }

    public function test_recovery_cannot_move_to_another_client_context(): void
    {
        $this->createTokenSession();
        $this->assertSame(200, $this->refresh(device: 'device-one')->getStatusCode());
        $this->assertSame(403, $this->refresh(device: 'device-two')->getStatusCode());
        $this->assertSame(200, $this->refresh(device: 'device-one')->getStatusCode());
    }

    public function test_revoked_deleted_and_expired_sessions_cannot_recover(): void
    {
        $record = $this->createTokenSession();
        $this->refresh();
        $record->update(['revocation_state' => 'revoked']);
        $response = $this->refresh();
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('SESSION_REVOKED', $response->getData(true)['code']);
        $record->update(['revocation_state' => 'revoking']);
        $this->assertSame(403, $this->refresh()->getStatusCode());
        $record->update(['revocation_state' => null, 'refresh_expires_at' => now()->subSecond()]);
        $this->assertSame('REFRESH_TOKEN_EXPIRED', $this->refresh()->getData(true)['code']);
        $this->assertSame(0, SessionTokenModel::count());
        $this->assertSame(403, $this->refresh()->getStatusCode());
    }

    public function test_logout_deletes_recovery_with_the_session(): void
    {
        $this->createTokenSession();
        $pair = $this->refresh()->getData(true);
        app(TokenController::class)->revoke(Request::create('/api/token/revoke', 'POST', [
            'access_token' => $pair['access_token'],
        ]));
        $this->assertSame(403, $this->refresh()->getStatusCode());
        $this->assertSame(403, $this->refresh($pair['refresh_token'])->getStatusCode());
    }

    public function test_malformed_recovery_fails_closed_without_issuing_another_pair(): void
    {
        $record = $this->createTokenSession();
        $pair = $this->refresh()->getData(true);
        $record->update(['refresh_recovery' => null]);
        $this->assertSame(403, $this->refresh()->getStatusCode());
        $this->assertSame(SessionTokenModel::digest($pair['refresh_token']), $record->fresh()->refresh_token);
    }

    public function test_v4_keeps_the_existing_envelope_and_explicit_rejection_codes(): void
    {
        $this->createTokenSession();
        $first = $this->postJson('/api/v4/auth/tokens/refresh', ['refresh_token' => 'old-refresh']);
        $first->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.token_type', 'bearer');
        $this->postJson('/api/v4/auth/tokens/refresh', ['refresh_token' => 'old-refresh'])
            ->assertOk()->assertJsonPath('data.access_token', $first->json('data.access_token'));
        $this->postJson('/api/v4/auth/tokens/refresh', ['refresh_token' => 'unknown'])
            ->assertStatus(403)->assertJsonPath('error.code', 'INVALID_REFRESH_TOKEN');
    }

    public function test_migration_rollback_preserves_existing_sessions_and_indexes(): void
    {
        $record = $this->createTokenSession();
        $migration = require database_path('migrations/2026_12_28_000001_add_session_refresh_recovery.php');
        $migration->down();
        $this->assertDatabaseHas('session_tokens', ['id' => $record->id]);
        $this->assertFalse(Schema::hasColumn('session_tokens', 'refresh_recovery'));
        Schema::table('session_tokens', fn (Blueprint $table) => $table->index('refresh_token', 'existing_refresh_index'));
        $migration->up();
        $migration->down();
        $this->assertTrue(Schema::hasIndex('session_tokens', 'existing_refresh_index'));
    }

    public function test_refresh_rate_limit_is_token_scoped_and_preserves_429_retry_after(): void
    {
        Route::middleware([V4ResponseEnvelope::class, 'throttle:token-refresh'])
            ->post('/refresh-limit-fixture', fn () => response()->json(['status' => 'success']));
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/refresh-limit-fixture', ['refresh_token' => 'one'])->assertOk();
        }
        $response = $this->postJson('/refresh-limit-fixture', ['refresh_token' => 'one']);
        $response->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED')->assertHeader('Retry-After');
        $this->postJson('/refresh-limit-fixture', ['refresh_token' => 'two'])->assertOk();
        $limiter = RateLimiter::limiter('token-refresh');
        $request = Request::create('/', 'POST', ['refresh_token' => 'two']);
        $limits = $limiter($request);
        $this->assertSame(600, $limits[1]->maxAttempts);
        $this->assertStringNotContainsString('two', $limits[0]->key);
    }
}
