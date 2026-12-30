<?php

namespace Tests\Feature;

use App\Http\Controllers\Concerns\ResolvesLoginDevices;
use App\Http\Controllers\HlsFolderController;
use App\Http\Controllers\New\MovieController;
use App\Http\Controllers\New\SubscriptionController as NewSubscriptionController;
use App\Http\Controllers\NewStreamController;
use App\Http\Controllers\RazorpayController;
use App\Http\Controllers\TokenController;
use App\Http\Controllers\WatchPositionController;
use App\Http\Middleware\OwnerDeviceMiddleware;
use App\Models\New\ActiveStream;
use App\Models\New\Devices;
use App\Models\New\Plan;
use App\Models\New\Subscription;
use App\Models\UserModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class V4PlaybackSecurityTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = (string) config('database.default');
        config([
            'database.default' => 'playback_testing',
            'database.connections.playback_testing' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
        ]);
        DB::purge('playback_testing');
        DB::reconnect('playback_testing');

        Schema::create('movie', function (Blueprint $table) {
            $table->increments('num');
            $table->string('id')->unique();
            $table->boolean('isPremium')->default(false);
            $table->boolean('isPayPerView')->default(false);
        });
        Schema::create('user', function (Blueprint $table) {
            $table->increments('num');
            $table->string('uid')->unique();
            $table->string('auth_phone')->nullable();
        });
        Schema::create('n_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->dateTime('start_at')->nullable();
            $table->dateTime('end_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('renewed_by')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_29_000001_add_subscription_lifecycle_ledger.php'))->up();
        Schema::create('n_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('device_type');
            $table->unsignedInteger('device_limit')->default(1);
            $table->decimal('price', 10, 2)->default(0);
            $table->unsignedInteger('duration_days')->default(30);
            $table->string('quality')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('n_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->string('user_id');
            $table->string('device_name')->nullable();
            $table->string('device_type');
            $table->string('device_token')->unique();
            $table->boolean('is_owner_device')->default(false);
            $table->dateTime('last_activity')->nullable();
            $table->string('status')->default('inactive');
            $table->timestamps();
        });
        Schema::create('n_active_streams', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->unsignedBigInteger('device_id');
            $table->string('device_type');
            $table->string('content_type')->nullable();
            $table->unsignedBigInteger('content_id')->nullable();
            $table->string('content_key')->nullable();
            $table->string('stream_token');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('last_ping')->nullable();
            $table->dateTime('viewed_at')->nullable();
            $table->string('status')->default('active');
        });
        Schema::create('session_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('access_token')->nullable();
            $table->string('refresh_token')->nullable();
            $table->dateTime('access_expires_at')->nullable();
            $table->string('device_id')->nullable();
            $table->dateTime('refresh_expires_at')->nullable();
            $table->string('device_name')->nullable();
            $table->timestamps();
        });
        Schema::create('n_stream_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('subscription_id');
            $table->unsignedBigInteger('device_id')->nullable();
            $table->string('event_type');
            $table->json('event_data')->nullable();
            $table->timestamps();
        });
        Schema::create('n_payment_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->string('user_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('movie_id')->nullable();
            $table->string('device_type')->nullable();
            $table->string('app_payment_type')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('currency')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('payment_gateway')->nullable();
            $table->string('transaction_id')->nullable();
            $table->string('status')->nullable();
            $table->string('payment_type')->nullable();
            $table->dateTime('payment_date')->nullable();
            $table->dateTime('expiry_date')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        DB::purge('playback_testing');
        config(['database.default' => $this->originalConnection]);

        parent::tearDown();
    }

    public function test_inactive_stream_pruning_keeps_active_and_recent_sessions(): void
    {
        $device = $this->device('user-a', 'device-a');
        $active = $this->stream($device, 'active-old-token');
        $active->update(['last_ping' => now()->subDays(3)]);
        $recentStopped = $this->stream($device, 'recent-stopped-token');
        $recentStopped->update([
            'status' => 'stopped',
            'last_ping' => now()->subHours(12),
        ]);
        $oldStopped = $this->stream($device, 'old-stopped-token');
        $oldStopped->update([
            'status' => 'stopped',
            'last_ping' => now()->subHours(25),
        ]);
        $oldExpired = $this->stream($device, 'old-expired-token');
        $oldExpired->update([
            'status' => 'expired',
            'last_ping' => now()->subHours(25),
        ]);

        $this->artisan('streams:prune-inactive', [
            '--hours' => 24,
            '--batch' => 1,
        ])->assertSuccessful();

        $this->assertDatabaseHas('n_active_streams', ['id' => $active->id]);
        $this->assertDatabaseHas('n_active_streams', ['id' => $recentStopped->id]);
        $this->assertDatabaseMissing('n_active_streams', ['id' => $oldStopped->id]);
        $this->assertDatabaseMissing('n_active_streams', ['id' => $oldExpired->id]);
    }

    public function test_stop_cannot_end_another_devices_stream(): void
    {
        $ownDevice = $this->device('user-a', 'device-a');
        $otherDevice = $this->device('user-b', 'device-b');
        $otherStream = $this->stream($otherDevice, 'other-stream-token');

        $request = Request::create('/api/v4/playback/sessions/stop', 'POST', [
            'auth_user_id' => 'user-a',
            'stream_token' => 'other-stream-token',
            'watch_position' => 10_000,
            'content_type' => 'movie',
            'movie_id' => 'movie-1',
            'duration' => 100_000,
        ]);
        $request->headers->set('Device-Token', $ownDevice->device_token);

        $response = $this->controller()->stop($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('active', $otherStream->fresh()->status);
    }

    public function test_stop_keeps_the_authenticated_device_active(): void
    {
        $device = $this->device('user-a', 'device-a', 'active');
        $stream = $this->stream($device, 'own-stream-token');
        $watchPositions = Mockery::mock(WatchPositionController::class);
        $watchPositions->shouldReceive('save')
            ->once()
            ->withArgs(fn (Request $request) => $request->input('user_id') === 'user-a')
            ->andReturn(response()->json(['status' => 'success']));

        $request = Request::create('/api/v4/playback/sessions/stop', 'POST', [
            'auth_user_id' => 'user-a',
            'user_id' => 'attacker-user',
            'stream_token' => 'own-stream-token',
            'watch_position' => 10_000,
            'content_type' => 'movie',
            'movie_id' => 'movie-1',
            'duration' => 100_000,
        ]);
        $request->headers->set('Device-Token', $device->device_token);

        $response = $this->controller($watchPositions)->stop($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('stopped', $stream->fresh()->status);
        $this->assertSame('active', $device->fresh()->status);
    }

    public function test_replaced_stop_token_is_identifiable_without_stopping_the_current_session(): void
    {
        $device = $this->device('user-a', 'device-a', 'active');
        $stream = $this->stream($device, 'replacement-token');
        $watchPositions = Mockery::mock(WatchPositionController::class);
        $watchPositions->shouldNotReceive('save');

        $request = Request::create('/api/v4/playback/sessions/stop', 'POST', [
            'auth_user_id' => 'user-a',
            'stream_token' => 'old-token',
            'watch_position' => 10_000,
            'content_type' => 'movie',
            'movie_id' => 'movie-1',
            'duration' => 100_000,
        ]);
        $request->headers->set('Device-Token', $device->device_token);

        $response = $this->controller($watchPositions)->stop($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('STREAM_SESSION_NOT_FOUND', $response->getData(true)['code']);
        $this->assertSame('replacement-token', $stream->fresh()->stream_token);
        $this->assertSame('active', $stream->fresh()->status);
        $this->assertSame('active', $device->fresh()->status);
    }

    public function test_stop_saves_progress_for_a_previously_inactive_stream(): void
    {
        $device = $this->device('user-a', 'device-a', 'active');
        $stream = $this->stream($device, 'inactive-stream-token');
        $stream->update(['status' => 'expired']);
        $watchPositions = Mockery::mock(WatchPositionController::class);
        $watchPositions->shouldReceive('save')
            ->once()
            ->withArgs(fn (Request $request) => $request->input('position') === 42_000)
            ->andReturn(response()->json(['status' => 'success']));

        $request = Request::create('/api/v4/playback/sessions/stop', 'POST', [
            'auth_user_id' => 'user-a',
            'stream_token' => 'inactive-stream-token',
            'watch_position' => 42_000,
            'content_type' => 'movie',
            'movie_id' => 'movie-1',
            'duration' => 100_000,
        ]);
        $request->headers->set('Device-Token', $device->device_token);

        $response = $this->controller($watchPositions)->stop($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('expired', $stream->fresh()->status);
        $this->assertSame('active', $device->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('playbackDeviceTypes')]
    public function test_owner_is_always_active_and_counts_toward_the_device_limit(string $deviceType, string $platform): void
    {
        DB::table('movie')->insert([
            'id' => 'premium-movie',
            'isPremium' => true,
            'isPayPerView' => false,
        ]);
        $plan = Plan::create([
            'name' => 'One mobile device',
            'device_type' => $deviceType,
            'device_limit' => 1,
            'price' => 100,
            'duration_days' => 30,
            'quality' => 'FULL_HD',
            'is_active' => true,
        ]);
        $subscription = Subscription::create([
            'user_id' => 'user-a',
            'plan_id' => $plan->id,
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
            'is_active' => true,
        ]);
        $owner = $this->device('user-a', 'owner-device', 'inactive');
        $owner->update([
            'subscription_id' => $subscription->id,
            'device_type' => $deviceType,
            'is_owner_device' => true,
        ]);
        $otherDevice = $this->device('user-a', 'other-device', 'inactive');
        $otherDevice->update([
            'subscription_id' => $subscription->id,
            'device_type' => $deviceType,
            'is_owner_device' => false,
        ]);

        $request = Request::create('/api/v4/playback/sessions', 'POST', [
            'auth_user_id' => 'user-a',
            'user_id' => 'user-a',
            'subscription_id' => $subscription->id,
            'movie_id' => 'premium-movie',
            'type' => 'movie',
            'device_type' => $deviceType,
            'platform' => $platform,
        ]);
        $request->headers->set('Device-Token', $otherDevice->device_token);

        $response = $this->controller()->start($request);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('active', $owner->fresh()->status);
        $this->assertSame('inactive', $otherDevice->fresh()->status);
    }

    public function test_start_rejects_a_subscription_owned_by_another_user(): void
    {
        DB::table('movie')->insert([
            'id' => 'premium-movie',
            'isPremium' => true,
            'isPayPerView' => false,
        ]);
        $subscription = Subscription::create([
            'user_id' => 'victim-user',
            'plan_id' => 1,
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
            'is_active' => true,
        ]);
        $device = $this->device('attacker-user', 'attacker-device');

        $request = Request::create('/api/v4/playback/sessions', 'POST', [
            'auth_user_id' => 'attacker-user',
            'user_id' => 'attacker-user',
            'subscription_id' => $subscription->id,
            'movie_id' => 'premium-movie',
            'type' => 'movie',
            'device_type' => 'mobile',
            'platform' => 'android',
        ]);
        $request->headers->set('Device-Token', $device->device_token);

        $response = $this->controller()->start($request);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull($device->fresh()->subscription_id);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('renewalDeviceTypes')]
    public function test_manual_renewal_keeps_owner_and_resets_shared_devices(string $deviceType): void
    {
        $plan = Plan::create([
            'name' => 'Browser plan',
            'device_type' => $deviceType,
            'device_limit' => 2,
            'price' => 100,
            'duration_days' => 30,
            'quality' => 'FULL_HD',
            'is_active' => true,
        ]);
        $subscription = Subscription::create([
            'user_id' => 'user-a',
            'plan_id' => $plan->id,
            'start_at' => now(),
            'end_at' => now()->addMonth(),
            'is_active' => true,
        ]);
        $owner = Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Owner browser',
            'device_type' => $deviceType,
            'device_token' => 'owner-browser',
            'is_owner_device' => true,
            'status' => 'inactive',
        ]);
        $activeBrowser = Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Current browser session',
            'device_type' => $deviceType,
            'device_token' => 'current-browser',
            'is_owner_device' => false,
            'status' => 'active',
        ]);
        $inactiveBrowser = Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Signed-in browser',
            'device_type' => $deviceType,
            'device_token' => 'inactive-browser',
            'is_owner_device' => false,
            'status' => 'inactive',
        ]);
        $activeStream = $this->stream($activeBrowser, 'shared-browser-stream');

        $request = Request::create('/api/v4/admin/subscriptions/renew', 'POST', [
            'subscription_id' => $subscription->id,
            'user_id' => 'user-a',
            'device_id' => $owner->device_token,
            'device_type' => $deviceType,
        ]);

        $response = $this->controller()->renew($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('active', $owner->fresh()->status);
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
        $this->assertSame('stopped', $activeStream->fresh()->status);
        $this->assertDatabaseMissing('n_devices', ['id' => $activeBrowser->id]);
        $this->assertDatabaseMissing('n_devices', ['id' => $inactiveBrowser->id]);
    }

    public function test_login_does_not_reset_an_active_non_owner_browser(): void
    {
        Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Owner browser',
            'device_type' => 'browser',
            'device_token' => 'owner-browser',
            'is_owner_device' => true,
            'status' => 'active',
        ]);
        $activeBrowser = Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Current browser',
            'device_type' => 'browser',
            'device_token' => 'current-browser',
            'is_owner_device' => false,
            'status' => 'active',
        ]);
        $user = new UserModel();
        $user->uid = 'user-a';
        $resolver = new class {
            use ResolvesLoginDevices;

            public function resolve(UserModel $user): array
            {
                return $this->resolveLoginDevice(
                    $user,
                    null,
                    'current-browser',
                    'Current browser',
                    'browser',
                );
            }
        };

        $result = $resolver->resolve($user);

        $this->assertFalse($result['is_owner_device']);
        $this->assertSame('active', $activeBrowser->fresh()->status);
    }

    public function test_logout_stops_playback_without_releasing_device_entitlement(): void
    {
        $recordId = DB::table('session_tokens')->insertGetId([
            'user_id' => 'user-a',
            'access_token' => 'logout-access-token',
            'refresh_token' => 'logout-refresh-token',
            'access_expires_at' => now()->addHour(),
            'refresh_expires_at' => now()->addMonth(),
            'device_id' => 'device-a',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $device = $this->device('user-a', 'device-a', 'active');
        $stream = $this->stream($device, 'logout-stream-token');
        $request = Request::create('/api/v4/auth/logout', 'POST', [
            'access_token' => 'logout-access-token',
            'user_id' => 'user-a',
        ]);

        $response = app(TokenController::class)->revoke($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('stopped', $stream->fresh()->status);
        $this->assertSame('active', $device->fresh()->status);
        $this->assertDatabaseMissing('session_tokens', [
            'access_token' => 'logout-access-token',
        ]);
    }

    public function test_new_session_tokens_are_hashed_at_rest_and_still_authenticate(): void
    {
        $tokens = app(TokenController::class)->generateTokens(
            'user-a',
            'Security test',
            'device-a',
        );

        $record = DB::table('session_tokens')
            ->where('user_id', 'user-a')
            ->first();

        $this->assertNotNull($record);
        $this->assertNotSame($tokens['access_token'], $record->access_token);
        $this->assertNotSame($tokens['refresh_token'], $record->refresh_token);
        $this->assertStringStartsWith('sha256:', $record->access_token);
        $this->assertSame(
            'user-a',
            TokenController::validateToken($tokens['access_token']),
        );
        $this->assertNull(TokenController::validateToken($record->access_token));
    }

    public function test_owner_only_actions_reject_a_shared_device(): void
    {
        Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Shared mobile',
            'device_type' => 'mobile',
            'device_token' => 'shared-mobile',
            'is_owner_device' => false,
            'status' => 'active',
        ]);
        $request = Request::create('/api/v4/billing/subscriptions', 'POST', [
            'auth_user_id' => 'user-a',
            'auth_device_id' => 'shared-mobile',
        ]);

        $response = app(OwnerDeviceMiddleware::class)->handle(
            $request,
            fn () => response()->json(['status' => 'success']),
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_owner_only_actions_fail_closed_without_device_identity(): void
    {
        $request = Request::create('/api/v4/account', 'PATCH', [
            'auth_user_id' => 'user-a',
        ]);

        $response = app(OwnerDeviceMiddleware::class)->handle(
            $request,
            fn () => response()->json(['status' => 'success']),
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_owner_only_actions_accept_the_verified_owner_device(): void
    {
        $this->device('user-a', 'owner-mobile', 'active');
        $request = Request::create('/api/v4/account', 'PATCH', [
            'auth_user_id' => 'user-a',
            'auth_device_id' => 'owner-mobile',
        ]);

        $response = app(OwnerDeviceMiddleware::class)->handle(
            $request,
            fn () => response()->json(['status' => 'success']),
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_pending_manual_subscription_does_not_reset_shared_devices(): void
    {
        DB::table('user')->insert([
            'uid' => 'user-a',
            'auth_phone' => '9999999999',
        ]);
        $plan = Plan::create([
            'name' => 'Browser plan',
            'device_type' => 'browser',
            'device_limit' => 2,
            'price' => 100,
            'duration_days' => 30,
            'quality' => 'FULL_HD',
            'is_active' => true,
        ]);
        $owner = Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Owner browser',
            'device_type' => 'browser',
            'device_token' => 'owner-browser',
            'is_owner_device' => true,
            'status' => 'active',
        ]);
        $sharedBrowser = Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Shared browser',
            'device_type' => 'browser',
            'device_token' => 'shared-browser',
            'is_owner_device' => false,
            'status' => 'active',
        ]);
        $streams = Mockery::mock(NewStreamController::class);
        $streams->shouldNotReceive('renew');
        $controller = new NewSubscriptionController(
            Mockery::mock(RazorpayController::class),
            $streams,
        );
        $request = Request::create('/api/v4/admin/subscriptions/with-payment', 'POST', [
            'user_id' => 'user-a',
            'plan_id' => $plan->id,
            'status' => 'pending',
            'payment_type' => 'new',
            'payment_method' => 'manual',
            'payment_gateway' => 'manual',
            'transaction_id' => 'pending-manual-1',
        ]);

        $response = $controller->createSubscriptionWithPayment($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertDatabaseHas('n_devices', ['id' => $owner->id]);
        $this->assertDatabaseHas('n_devices', ['id' => $sharedBrowser->id]);
        $this->assertDatabaseHas('n_payment_histories', [
            'transaction_id' => 'pending-manual-1',
            'status' => 'pending',
        ]);
    }

    public function test_manual_desktop_subscription_creates_payment_and_runs_real_device_renewal(): void
    {
        DB::table('user')->insert(['uid' => 'desktop-user', 'auth_phone' => '9999999999']);
        $plan = Plan::create([
            'name' => 'Desktop plan', 'device_type' => 'desktop', 'device_limit' => 2,
            'price' => 149, 'duration_days' => 30, 'quality' => 'FULL_HD', 'is_active' => true,
        ]);
        $owner = Devices::create([
            'user_id' => 'desktop-user', 'device_name' => 'My Mac', 'device_type' => 'desktop',
            'device_token' => 'desktop-owner', 'is_owner_device' => true, 'status' => 'active',
        ]);
        $sharedDesktop = Devices::create([
            'user_id' => 'desktop-user', 'device_name' => 'Shared desktop', 'device_type' => 'desktop',
            'device_token' => 'desktop-shared', 'is_owner_device' => false, 'status' => 'active',
        ]);
        $phone = Devices::create([
            'user_id' => 'desktop-user', 'device_name' => 'Phone', 'device_type' => 'mobile',
            'device_token' => 'mobile-owner', 'is_owner_device' => true, 'status' => 'active',
        ]);
        $controller = new NewSubscriptionController(Mockery::mock(RazorpayController::class), $this->controller());
        $request = Request::create('/api/v4/admin/subscriptions/with-payment', 'POST', [
            'user_id' => 'desktop-user', 'plan_id' => $plan->id,
            'payment_type' => 'new', 'status' => 'success',
            'transaction_id' => 'manual-desktop-test',
        ]);

        Schema::table('n_payment_histories', function (Blueprint $table) {
            $table->enum('device_type', ['mobile', 'browser', 'tv'])->nullable()->change();
        });
        $failed = $controller->createSubscriptionWithPayment($request);
        $this->assertSame(500, $failed->getStatusCode());
        $this->assertStringContainsString('device_type', $failed->getData(true)['error']);
        $this->assertDatabaseMissing('n_subscriptions', ['user_id' => 'desktop-user']);
        $this->assertDatabaseMissing('n_payment_histories', ['transaction_id' => 'manual-desktop-test']);
        $this->assertNull($owner->fresh()->subscription_id);
        $this->assertDatabaseHas('n_devices', ['id' => $sharedDesktop->id]);

        (require database_path('migrations/2026_11_03_000001_add_desktop_to_payment_history_device_type.php'))->up();
        $response = $controller->createSubscriptionWithPayment($request);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $subscription = Subscription::where('user_id', 'desktop-user')->firstOrFail();
        $this->assertSame($plan->id, $subscription->plan_id);
        $this->assertDatabaseHas('n_payment_histories', [
            'subscription_id' => $subscription->id, 'plan_id' => $plan->id,
            'device_type' => 'desktop', 'amount' => 149, 'status' => 'success',
        ]);
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
        $this->assertDatabaseMissing('n_devices', ['id' => $sharedDesktop->id]);
        $this->assertDatabaseHas('n_devices', ['id' => $phone->id]);
        $this->assertDatabaseHas('n_stream_events', [
            'subscription_id' => $subscription->id, 'event_type' => 'renew',
        ]);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_successful_manual_subscription_rolls_back_when_device_reset_fails(): void
    {
        DB::table('user')->insert([
            'uid' => 'user-a',
            'auth_phone' => '9999999999',
        ]);
        $plan = Plan::create([
            'name' => 'Browser plan',
            'device_type' => 'browser',
            'device_limit' => 2,
            'price' => 100,
            'duration_days' => 30,
            'quality' => 'FULL_HD',
            'is_active' => true,
        ]);
        $owner = Devices::create([
            'user_id' => 'user-a',
            'device_name' => 'Owner browser',
            'device_type' => 'browser',
            'device_token' => 'owner-browser',
            'is_owner_device' => true,
            'status' => 'active',
        ]);
        $streams = Mockery::mock(NewStreamController::class);
        $streams->shouldReceive('renew')
            ->once()
            ->andReturn(response()->json([
                'status' => 'error',
                'message' => 'Device reset rejected',
            ], 403));
        $controller = new NewSubscriptionController(
            Mockery::mock(RazorpayController::class),
            $streams,
        );
        $request = Request::create('/api/v4/admin/subscriptions/with-payment', 'POST', [
            'user_id' => 'user-a',
            'plan_id' => $plan->id,
            'status' => 'success',
            'payment_type' => 'new',
            'payment_method' => 'manual',
            'payment_gateway' => 'manual',
            'transaction_id' => 'failed-reset-1',
        ]);

        $response = $controller->createSubscriptionWithPayment($request);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertDatabaseMissing('n_subscriptions', ['user_id' => 'user-a']);
        $this->assertDatabaseMissing('n_payment_histories', [
            'transaction_id' => 'failed-reset-1',
        ]);
        $this->assertNull($owner->fresh()->subscription_id);
    }

    public function test_desktop_login_keeps_existing_device_owners_and_shares_one_desktop_category(): void
    {
        Schema::table('n_devices', fn (Blueprint $table) => $table->string('platform')->nullable());
        $user = new UserModel();
        $user->uid = 'user-a';
        $resolver = new class {
            use ResolvesLoginDevices;

            public function login(UserModel $user, string $id, string $type, ?string $platform = null): array
            {
                return $this->resolveLoginDevice($user, null, $id, $id, $type, $platform);
            }
        };

        foreach (['mobile', 'browser', 'tv'] as $type) {
            $this->assertTrue($resolver->login($user, $type.'-owner', $type)['is_owner_device']);
        }
        $legacyDevices = Devices::orderBy('id')->get()->toArray();

        $windows = $resolver->login($user, 'windows-install-id', 'desktop', 'windows');
        $mac = $resolver->login($user, 'mac-install-id', 'desktop', 'macos');
        $this->assertTrue($windows['is_owner_device']);
        $this->assertFalse($mac['is_owner_device']);
        $this->assertSame('desktop', $windows['device']->device_type);
        $this->assertSame('windows', $windows['device']->platform);
        $this->assertSame('macos', $mac['device']->platform);
        $this->assertSame('inactive', $mac['device']->status);

        $mac['device']->update(['status' => 'active']);
        $again = $resolver->login($user, 'mac-install-id', 'desktop');
        $this->assertSame($mac['device']->id, $again['device']->id);
        $this->assertSame('active', $again['device']->status);
        $this->assertSame('macos', $again['device']->platform);
        $this->assertSame($legacyDevices, Devices::whereIn('device_type', ['mobile', 'browser', 'tv'])->orderBy('id')->get()->toArray());
    }

    public function test_desktop_subscription_filter_does_not_return_a_mobile_plan(): void
    {
        foreach (['mobile', 'desktop'] as $type) {
            $plan = Plan::create([
                'name' => ucfirst($type).' plan', 'device_type' => $type,
                'device_limit' => 1, 'price' => 100, 'duration_days' => 30,
            ]);
            Subscription::create([
                'user_id' => 'user-a', 'plan_id' => $plan->id,
                'start_at' => now()->subDay(), 'end_at' => now()->addDay(), 'is_active' => true,
            ]);
        }
        Schema::create('n_plan_features', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
        });
        $subscriptions = new NewSubscriptionController(Mockery::mock(RazorpayController::class), $this->controller());
        $response = $subscriptions->getByUser(Request::create('/', 'GET', ['device_type' => 'desktop']), 'user-a');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('desktop', $response->getData(true)['plan']['device_type']);
        $this->assertSame(2, Subscription::count());
    }

    public function test_desktop_cannot_play_using_an_existing_mobile_subscription(): void
    {
        DB::table('movie')->insert(['id' => 'premium-movie', 'isPremium' => true, 'isPayPerView' => false]);
        $plan = Plan::create([
            'name' => 'Mobile plan', 'device_type' => 'mobile',
            'device_limit' => 1, 'price' => 100, 'duration_days' => 30,
        ]);
        $subscription = Subscription::create([
            'user_id' => 'user-a', 'plan_id' => $plan->id,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(), 'is_active' => true,
        ]);
        $device = $this->device('user-a', 'desktop-install-id', 'active');
        $device->update(['device_type' => 'desktop']);
        $before = $device->fresh()->toArray();
        $request = Request::create('/', 'POST', [
            'auth_user_id' => 'user-a', 'user_id' => 'user-a',
            'subscription_id' => $subscription->id, 'movie_id' => 'premium-movie',
            'type' => 'movie', 'device_type' => 'desktop', 'platform' => 'windows',
        ]);
        $request->headers->set('Device-Token', $device->device_token);

        $response = $this->controller()->start($request);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame($before, $device->fresh()->toArray());
        $this->assertSame(0, ActiveStream::count());
    }

    public static function otpStorageFormats(): array
    {
        return [['legacy', false], ['keyed', false], ['keyed', true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otpStorageFormats')]
    public function test_desktop_otp_login_persists_the_os_and_shares_a_desktop_owner(string $format, bool $legacyController): void
    {
        Schema::table('n_devices', fn (Blueprint $table) => $table->string('platform')->nullable());
        Schema::table('user', function (Blueprint $table) {
            $table->string('device_id')->nullable();
            $table->string('device_name')->nullable();
            $table->timestamps();
        });
        Schema::create('otp_requests', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('otp_code');
            $table->dateTime('expires_at');
        });
        DB::table('user')->insert(['uid' => 'user-a']);
        $tokens = Mockery::mock(TokenController::class);
        $tokens->shouldReceive('generateTokens')->twice()->andReturn([
            'access_token' => 'test-access', 'refresh_token' => 'test-refresh',
        ]);
        $otp = new \App\Http\Controllers\OTPController(
            Mockery::mock(\App\Http\Controllers\WhatsAppController::class),
            $tokens,
            Mockery::mock(\App\Http\Controllers\New\DeviceController::class),
        );
        if ($legacyController) {
            $otp = new \App\Http\Controllers\VerifyOTPController($otp);
        }
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32))]);
        foreach (['windows', 'macos'] as $platform) {
            DB::table('otp_requests')->insert([
                'user_id' => 'user-a', 'otp_code' => $format === 'keyed'
                    ? \App\Services\OtpCodeHasher::make('765432', 'user-a')
                    : \Illuminate\Support\Facades\Hash::make('765432'),
                'expires_at' => now()->addMinutes(5),
            ]);
            $request = Request::create('/', 'POST', [
                'user_id' => 'user-a', 'otp' => '765432',
                'device_id' => $platform.'-install', 'device_name' => $platform,
                'device_type' => 'desktop',
            ]);
            $request->headers->set('X-Client-Platform', $platform);
            $response = $otp->verify($request);
            $this->assertSame('success', $response->getData(true)['status']);
            $this->assertDatabaseHas('n_devices', [
                'device_token' => $platform.'-install', 'device_type' => 'desktop', 'platform' => $platform,
            ]);
            $this->assertSame(404, $otp->verify($request)->getStatusCode());
        }
        $this->assertSame(0, DB::table('otp_requests')->count());
        $this->assertSame(1, Devices::where('device_type', 'desktop')->where('is_owner_device', true)->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nativeMacMediaCases')]
    public function test_native_mac_uses_ios_media_preparation_without_changing_desktop_identity(
        string $platform, ?string $format, array $links, ?string $conversion, ?string $expected
    ): void {
        DB::table('movie')->insert(['id' => 'native-movie', 'isPremium' => false, 'isPayPerView' => false]);
        $device = $this->device('user-a', 'mac-install', 'active');
        $device->update(['device_type' => 'desktop']);
        $movies = Mockery::mock(MovieController::class);
        $movies->shouldReceive('getLink')->once()->andReturn(response()->json([
            'status' => 'success', 'title' => 'Native movie', 'links' => $links,
        ]));
        $watch = Mockery::mock(WatchPositionController::class);
        $watch->shouldReceive('getWatchPosition')->once()->andReturn(response()->json([
            'status' => 'success', 'watchPosition' => 6000,
        ]));
        $hls = Mockery::mock(HlsFolderController::class);
        if ($conversion !== null) {
            $hls->shouldReceive('check')->once()->withArgs(fn (Request $request) =>
                $request->input('url') === ($links['url'] ?? $links['dash_url'])
            )->andReturn(response()->json(['status' => 'success', 'data' => ['stream_url' => $conversion ?: null]]));
        } else {
            $hls->shouldNotReceive('check');
        }
        $ads = Mockery::mock(\App\Http\Controllers\Api\V4\AdServingController::class);
        $ads->shouldReceive('serve')->andReturnUsing(function (Request $request) use ($platform, $format) {
            $this->assertSame($platform, $request->input('platform'));
            $this->assertSame('desktop', $request->header('X-Device-Type'));
            $this->assertSame($platform === 'macos' && $format === 'hls' ? 'hls' : null, $request->input('playback_format'));
            return response()->json(['success' => true, 'data' => null]);
        });
        $controller = new NewStreamController($hls, $movies, $watch, $ads);
        $request = Request::create('/', 'POST', [
            'auth_user_id' => 'user-a', 'user_id' => 'user-a', 'movie_id' => 'native-movie',
            'type' => 'movie', 'device_type' => 'desktop', 'platform' => $platform, 'playback_format' => $format,
        ]);
        $request->headers->set('Device-Token', $device->device_token);
        $response = $controller->start($request);
        $data = $response->getData(true);
        if ($expected !== null) {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($expected, $data['movie_links']['links']);
            $this->assertSame(6000, $data['watch_position']);
            $this->assertDatabaseHas('n_active_streams', ['device_id' => $device->id, 'device_type' => 'desktop', 'status' => 'active']);
        } else {
            $this->assertSame('error', $data['status']);
            $this->assertDatabaseMissing('n_active_streams', ['device_id' => $device->id, 'status' => 'active']);
        }
    }

    public static function nativeMacMediaCases(): array
    {
        $dash = 'https://media.example.test/movie/manifest.mpd';
        $hls = 'https://media.example.test/movie/master.m3u8';
        $mp4 = 'https://media.example.test/movie/video.mp4';
        return [
            'native prefers supplied hls' => ['macos', 'hls', ['dash_url' => $dash, 'hls_url' => $hls], null, $hls],
            'native converts dash like ios' => ['macos', 'hls', ['dash_url' => $dash], $hls, $hls],
            'native direct file fallback' => ['macos', 'hls', ['url' => $mp4], '', $mp4],
            'native failed conversion releases seat' => ['macos', 'hls', ['dash_url' => $dash], '', null],
            'mac electron keeps dash' => ['macos', null, ['dash_url' => $dash, 'hls_url' => $hls], null, $dash],
            'windows keeps dash' => ['windows', 'hls', ['dash_url' => $dash, 'hls_url' => $hls], null, $dash],
        ];
    }

    public function test_desktop_playback_creates_a_desktop_stream_and_saves_progress_on_stop(): void
    {
        DB::table('movie')->insert(['id' => 'free-movie', 'isPremium' => false, 'isPayPerView' => false]);
        $device = $this->device('user-a', 'windows-install', 'active');
        $device->update(['device_type' => 'desktop']);
        $movies = Mockery::mock(MovieController::class);
        $movies->shouldReceive('getLink')->once()->andReturn(response()->json([
            'status' => 'success', 'title' => 'Free movie',
            'links' => ['dash_url' => 'https://media.example.test/movie/manifest.mpd'],
        ]));
        $watch = Mockery::mock(WatchPositionController::class);
        $watch->shouldReceive('getWatchPosition')->once()->andReturn(response()->json([
            'status' => 'success', 'watchPosition' => 15000,
        ]));
        $watch->shouldReceive('save')->once()->withArgs(fn (Request $request) =>
            $request->input('user_id') === 'user-a' && $request->input('position') === 25000
        )->andReturn(response()->json(['status' => 'success']));
        $ads = Mockery::mock(\App\Http\Controllers\Api\V4\AdServingController::class);
        $ads->shouldReceive('serve')->andReturn(response()->json(['success' => true, 'data' => null]));
        $controller = new NewStreamController(Mockery::mock(HlsFolderController::class), $movies, $watch, $ads);
        $request = Request::create('/', 'POST', [
            'auth_user_id' => 'user-a', 'user_id' => 'user-a',
            'movie_id' => 'free-movie', 'type' => 'movie', 'device_type' => 'desktop', 'platform' => 'windows',
        ]);
        $request->headers->set('Device-Token', $device->device_token);
        $response = $controller->start($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $response->getData(true)['status']);
        $this->assertSame(15000, $response->getData(true)['watch_position']);
        $this->assertDatabaseHas('n_active_streams', ['device_id' => $device->id, 'device_type' => 'desktop', 'status' => 'active']);

        $stop = Request::create('/', 'POST', [
            'auth_user_id' => 'user-a', 'stream_token' => $response->getData(true)['stream_token'],
            'movie_id' => 'free-movie', 'content_type' => 'movie', 'watch_position' => 25000, 'duration' => 100000,
        ]);
        $stop->headers->set('Device-Token', $device->device_token);
        $this->assertSame(200, $controller->stop($stop)->getStatusCode());
        $this->assertDatabaseHas('n_active_streams', ['device_id' => $device->id, 'status' => 'stopped']);
    }

    public function test_qr_scanning_phone_cannot_replace_the_desktop_install_identity(): void
    {
        Schema::table('n_devices', fn (Blueprint $table) => $table->string('platform')->nullable());
        Schema::table('user', function (Blueprint $table) {
            $table->string('device_id')->nullable();
            $table->string('device_name')->nullable();
            $table->timestamps();
        });
        DB::table('user')->insert(['uid' => 'user-a']);
        $class = \App\Http\Controllers\New\QRSessionController::class;
        $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $reference = Mockery::mock();
        $reference->shouldReceive('getValue')->once()->andReturn([
            'type' => 'login', 'device_type' => 'desktop', 'platform' => 'macos',
            'device_id' => 'mac-install-id', 'device_name' => 'My Mac', 'expires_at' => time() + 120,
        ]);
        $reference->shouldReceive('update')->twice();
        $database = Mockery::mock();
        $database->shouldReceive('getReference')->once()->with('qr_sessions/test-token')->andReturn($reference);
        $tokens = Mockery::mock(TokenController::class);
        $tokens->shouldReceive('generateTokens')->once()->with('user-a', 'My Mac', 'mac-install-id')
            ->andReturn(['access_token' => 'test-access', 'refresh_token' => 'test-refresh']);
        (new \ReflectionProperty($class, 'database'))->setValue($controller, $database);
        (new \ReflectionProperty($class, 'tokenController'))->setValue($controller, $tokens);
        $request = Request::create('/', 'POST', [
            'token' => 'test-token', 'user_id' => 'user-a',
            'device_id' => 'scanning-phone-id', 'device_name' => 'My phone', 'device_type' => 'mobile',
        ]);
        $request->headers->set('X-Client-Platform', 'android');
        $response = $controller->verify($request);
        $this->assertSame('success', $response->getData(true)['status']);
        $this->assertDatabaseHas('n_devices', [
            'device_token' => 'mac-install-id', 'device_name' => 'My Mac',
            'device_type' => 'desktop', 'platform' => 'macos',
        ]);
        $this->assertSame(0, Devices::where('device_token', 'scanning-phone-id')->count());
    }

    public static function playbackDeviceTypes(): array
    {
        return [['mobile', 'android'], ['browser', 'web'], ['tv', 'android-tv'], ['desktop', 'windows'], ['desktop', 'macos']];
    }

    public static function renewalDeviceTypes(): array
    {
        return [['mobile'], ['browser'], ['tv'], ['desktop']];
    }

    private function switchFixture(): array
    {
        DB::table('user')->insert(['uid' => 'switch-user']);
        $mobile = Plan::create(['name' => 'Mobile', 'device_type' => 'mobile', 'device_limit' => 3, 'price' => 99, 'duration_days' => 30, 'is_active' => true]);
        $desktop = Plan::create(['name' => 'Desktop', 'device_type' => 'desktop', 'device_limit' => 1, 'price' => 199, 'duration_days' => 90, 'is_active' => true]);
        $subscription = Subscription::create(['user_id' => 'switch-user', 'plan_id' => $mobile->id, 'start_at' => now()->subDays(3), 'end_at' => now()->addDays(12), 'is_active' => true]);
        $owner = $this->device('switch-user', 'switch-mobile', 'active');
        $owner->update(['subscription_id' => $subscription->id]);
        $target = $this->device('switch-user', 'switch-desktop', 'active');
        $target->update(['device_type' => 'desktop']);
        $shared = $this->device('switch-user', 'switch-shared', 'active');
        $shared->update(['device_type' => 'desktop', 'is_owner_device' => false]);
        $blocked = $this->device('switch-user', 'switch-blocked', 'blocked');
        $blocked->update(['device_type' => 'desktop', 'is_owner_device' => false]);
        $stream = $this->stream($owner, 'switch-stream');
        $stream->update(['subscription_id' => $subscription->id]);
        return compact('mobile', 'desktop', 'subscription', 'owner', 'target', 'shared', 'blocked', 'stream');
    }

    private function updateSubscription(int $id, array $payload)
    {
        $controller = new NewSubscriptionController(Mockery::mock(RazorpayController::class), $this->controller());
        return $controller->update(Request::create('/admin/subscriptions/'.$id, 'PUT', $payload), $id);
    }

    public function test_admin_switch_rebinds_desktop_and_revokes_old_playback_without_extending_paid_time(): void
    {
        extract($this->switchFixture());
        $subscription->refresh();
        $dates = [$subscription->getRawOriginal('start_at'), $subscription->getRawOriginal('end_at')];
        DB::table('n_payment_histories')->insert(['user_id' => 'switch-user', 'subscription_id' => $subscription->id,
            'plan_id' => $mobile->id, 'device_type' => 'mobile', 'amount' => 99, 'status' => 'success']);
        $payment = (array) DB::table('n_payment_histories')->first();
        $unrelated = $this->stream($target, 'free-playback');
        $response = $this->updateSubscription($subscription->id, ['plan_id' => $desktop->id]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame($desktop->id, $subscription->fresh()->plan_id);
        $this->assertSame($dates, [$subscription->fresh()->getRawOriginal('start_at'), $subscription->fresh()->getRawOriginal('end_at')]);
        $this->assertNull($owner->fresh()->subscription_id);
        $this->assertTrue($owner->fresh()->is_owner_device);
        $this->assertSame($subscription->id, $target->fresh()->subscription_id);
        $this->assertSame('active', $target->fresh()->status);
        $this->assertSame('inactive', $shared->fresh()->status);
        $this->assertSame('blocked', $blocked->fresh()->status);
        $this->assertSame('stopped', $stream->fresh()->status);
        $this->assertSame('active', $unrelated->fresh()->status);
        $this->assertSame($payment, (array) DB::table('n_payment_histories')->first());
        $this->assertDatabaseCount('n_payment_histories', 1);
        $this->assertDatabaseHas('n_stream_events', ['subscription_id' => $subscription->id, 'event_type' => 'renew']);
        // The old device/token cannot acknowledge the stopped paid session.
        $request = Request::create('/stream/ping', 'POST', ['auth_user_id' => 'switch-user', 'auth_device_id' => 'switch-mobile',
            'device_id' => 'switch-mobile', 'stream_token' => 'switch-stream', 'subscription_id' => $subscription->id, 'movie_id' => 'movie-1']);
        $this->assertGreaterThanOrEqual(400, $this->controller()->ping($request)->getStatusCode());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('renewalDeviceTypes')]
    public function test_admin_can_choose_a_device_without_selecting_a_plan(string $type): void
    {
        extract($this->switchFixture());
        $subscription->refresh();
        $dates = [$subscription->getRawOriginal('start_at'), $subscription->getRawOriginal('end_at')];
        if ($type !== 'mobile') {
            $desktop->update(['device_type' => $type]);
            // Prefer a plan with the current duration over the older 90-day plan.
            $expected = Plan::create(['name' => 'Matching plan', 'device_type' => $type,
                'duration_days' => 30, 'price' => 199, 'is_active' => true]);
        } else {
            $expected = $mobile;
        }
        $response = $this->updateSubscription($subscription->id, ['device_type' => $type]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame($expected->id, $subscription->fresh()->plan_id);
        $this->assertSame($type, $subscription->fresh()->plan->device_type);
        $this->assertSame($dates, [$subscription->fresh()->getRawOriginal('start_at'), $subscription->fresh()->getRawOriginal('end_at')]);
        $this->assertSame($type === 'mobile' ? 'active' : 'stopped', $stream->fresh()->status);
        $this->assertDatabaseCount('n_payment_histories', 0);
    }

    public function test_admin_device_selection_rejects_invalid_unavailable_and_duplicate_categories(): void
    {
        extract($this->switchFixture());
        Subscription::create(['user_id' => 'switch-user', 'plan_id' => $desktop->id, 'start_at' => now(), 'end_at' => now()->addDays(5), 'is_active' => true]);
        $desktop->update(['is_active' => false]);
        foreach ([['device_type' => 'desktop'], ['device_type' => 'console'],
            ['device_type' => ['mobile', 'tv']], ['device_type' => 'tv', 'plan_id' => $desktop->id]] as $payload) {
            try {
                $this->updateSubscription($subscription->id, $payload);
                $this->fail('Invalid device selection must be rejected.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertArrayHasKey('device_type', $error->errors());
            }
        }
        $desktop->update(['is_active' => true]);
        try {
            $this->updateSubscription($subscription->id, ['device_type' => 'desktop']);
            $this->fail('Duplicate active category must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('device_type', $error->errors());
        }
        $this->assertSame($mobile->id, $subscription->fresh()->plan_id);
        $this->assertSame('active', $stream->fresh()->status);
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
        $this->assertDatabaseCount('n_stream_events', 0);
    }

    public function test_admin_switch_rejects_an_existing_target_subscription_without_side_effects(): void
    {
        extract($this->switchFixture());
        Subscription::create(['user_id' => 'switch-user', 'plan_id' => $desktop->id, 'start_at' => now(), 'end_at' => now()->addDays(5), 'is_active' => true]);
        try {
            $this->updateSubscription($subscription->id, ['plan_id' => $desktop->id]);
            $this->fail('Duplicate active category must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('plan_id', $error->errors());
        }
        $this->assertSame($mobile->id, $subscription->fresh()->plan_id);
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
        $this->assertSame('active', $stream->fresh()->status);
        $this->assertDatabaseCount('n_stream_events', 0);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_admin_same_category_downgrade_resets_shared_access_and_streams(): void
    {
        extract($this->switchFixture());
        $desktop->update(['device_type' => 'mobile']);
        $shared->update(['device_type' => 'mobile', 'subscription_id' => $subscription->id]);
        $this->assertSame(200, $this->updateSubscription($subscription->id, ['plan_id' => $desktop->id])->getStatusCode());
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
        $this->assertSame('active', $owner->fresh()->status);
        $this->assertSame('inactive', $shared->fresh()->status);
        $this->assertSame('stopped', $stream->fresh()->status);
    }

    public function test_admin_switch_rejects_inactive_plans_and_invalid_merged_dates(): void
    {
        extract($this->switchFixture());
        $desktop->update(['is_active' => false]);
        foreach ([['plan_id' => $desktop->id], ['end_at' => now()->subYear()->toDateString()]] as $payload) {
            try {
                $this->updateSubscription($subscription->id, $payload);
                $this->fail('Invalid edit must be rejected.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }
        $this->assertSame($mobile->id, $subscription->fresh()->plan_id);
        $this->assertSame('active', $stream->fresh()->status);
    }

    public function test_admin_date_edit_preserves_devices_and_deactivation_stops_playback(): void
    {
        extract($this->switchFixture());
        $date = now()->addDays(20)->toDateString();
        $this->assertSame(200, $this->updateSubscription($subscription->id, ['end_at' => $date])->getStatusCode());
        $this->assertSame($date.' 23:59:59', $subscription->fresh()->getRawOriginal('end_at'));
        $this->assertSame('active', $stream->fresh()->status);
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
        $this->assertSame(200, $this->updateSubscription($subscription->id, ['is_active' => false])->getStatusCode());
        $this->assertSame('stopped', $stream->fresh()->status);
        $this->assertDatabaseCount('n_stream_events', 0);
    }

    public function test_admin_can_shorten_expiry_and_the_override_is_recorded(): void
    {
        extract($this->switchFixture());
        $previous = $subscription->effectiveEndAt()->toDateTimeString();
        $newEnd = now()->addDay()->setTime(15, 12, 34);
        $response = $this->updateSubscription($subscription->id, ['end_at' => $newEnd->toDateTimeString()]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame($newEnd->toDateTimeString(), $subscription->fresh()->getRawOriginal('end_at'));
        $this->assertSame('instant', $subscription->fresh()->expiry_mode);
        $this->assertSame('active', $stream->fresh()->status);
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
        $grant = DB::table('n_subscription_grants')->where('subscription_id', $subscription->id)->first();
        $this->assertSame('manual_adjustment', $grant->kind);
        $this->assertSame('admin', $grant->source);
        $this->assertSame($previous, $grant->previous_expiry);
        $this->assertSame($newEnd->toDateTimeString(), $grant->resulting_expiry);
    }

    public function test_admin_can_set_expiry_in_the_past_and_current_playback_is_revoked(): void
    {
        extract($this->switchFixture());
        $newStart = now()->subDays(10);
        $newEnd = now()->subDay();
        $response = $this->updateSubscription($subscription->id, [
            'start_at' => $newStart->toDateTimeString(), 'end_at' => $newEnd->toDateTimeString(),
        ]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame($newEnd->toDateTimeString(), $subscription->fresh()->getRawOriginal('end_at'));
        $this->assertSame($newStart->toDateTimeString(), $subscription->fresh()->getRawOriginal('start_at'));
        $this->assertFalse($subscription->fresh()->isActive());
        $this->assertSame('stopped', $stream->fresh()->status);
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
    }

    public function test_admin_switch_audit_failure_rolls_back_plan_devices_and_streams(): void
    {
        extract($this->switchFixture());
        Schema::drop('n_stream_events');
        $response = $this->updateSubscription($subscription->id, ['plan_id' => $desktop->id]);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame($mobile->id, $subscription->fresh()->plan_id);
        $this->assertSame($subscription->id, $owner->fresh()->subscription_id);
        $this->assertNull($target->fresh()->subscription_id);
        $this->assertSame('active', $stream->fresh()->status);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_admin_switch_retry_keeps_new_sessions_and_creates_only_one_audit_event(): void
    {
        extract($this->switchFixture());
        $this->updateSubscription($subscription->id, ['plan_id' => $desktop->id]);
        $session = $this->stream($target, 'after-switch');
        $session->update(['subscription_id' => $subscription->id]);
        $this->updateSubscription($subscription->id, ['plan_id' => $desktop->id]);
        $this->assertSame('active', $session->fresh()->status);
        $this->assertDatabaseCount('n_stream_events', 1);
        $request = Request::create('/stream/ping', 'POST', ['auth_user_id' => 'switch-user',
            'auth_device_id' => 'switch-desktop', 'stream_token' => 'after-switch']);
        $this->assertSame(200, $this->controller()->ping($request)->getStatusCode());
        $request->merge(['auth_device_id' => 'switch-mobile']);
        $this->assertSame(403, $this->controller()->ping($request)->getStatusCode());
    }

    public function test_switch_with_no_registered_target_device_is_ready_for_first_login(): void
    {
        extract($this->switchFixture());
        Devices::where('device_type', 'desktop')->delete();
        Schema::table('n_devices', fn (Blueprint $table) => $table->string('platform')->nullable());
        $this->assertSame(200, $this->updateSubscription($subscription->id, ['plan_id' => $desktop->id])->getStatusCode());
        $resolver = new class {
            use ResolvesLoginDevices;
            public function login(UserModel $user, Subscription $subscription): array
            {
                return $this->resolveLoginDevice($user, $subscription, 'new-windows-device', 'Windows PC', 'desktop', 'windows');
            }
        };
        $result = $resolver->login(UserModel::where('uid', 'switch-user')->firstOrFail(), $subscription->fresh());
        $this->assertTrue($result['is_owner_device']);
        $this->assertSame($subscription->id, $result['device']->subscription_id);
        $this->assertSame('desktop', $result['device']->device_type);
    }

    public function test_switch_device_migration_preserves_identity_and_rejects_lossy_rollback(): void
    {
        extract($this->switchFixture());
        // Exercise migration against a legacy required subscription column.
        Devices::whereNull('subscription_id')->delete();
        Schema::table('n_devices', fn (Blueprint $table) => $table->unsignedBigInteger('subscription_id')->nullable(false)->change());
        $migration = require database_path('migrations/2026_11_22_000001_allow_unbound_subscription_devices.php');
        $migration->up();
        $this->updateSubscription($subscription->id, ['plan_id' => $desktop->id]);
        $this->assertNull($owner->fresh()->subscription_id);
        try {
            $migration->down();
            $this->fail('Rollback must preserve unbound devices.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('unbound devices', $error->getMessage());
        }
        $this->assertDatabaseHas('n_devices', ['device_token' => 'switch-mobile', 'is_owner_device' => true]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('holidayPlaybackCases')]
    public function test_holiday_playback_and_cutoff(string $type, bool $expired, bool $ppv, bool $blocked, bool $seasonPpv, int $expected): void
    {
        config(['playback.holiday_free_enabled' => true]);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 23:59:59', 'Asia/Kolkata'));
        $flags = ['id' => 'holiday-content', 'isPremium' => true, 'isPayPerView' => $ppv, 'status' => 'Published'];
        Schema::table('movie', function (Blueprint $table) {
            $table->string('status')->nullable();
            $table->boolean('isEnable')->default(true);
        });
        if ($type === 'episode') {
            Schema::create('seasons', function (Blueprint $table) {
                $table->increments('num');
                $table->string('id');
                $table->boolean('isPayPerView');
            });
            Schema::create('episodes', function (Blueprint $table) {
                $table->increments('num');
                $table->string('id');
                $table->string('season_id');
                $table->string('status');
                $table->boolean('is_active')->default(true);
                $table->boolean('isPremium');
                $table->boolean('isPayPerView');
            });
            DB::table('seasons')->insert(['id' => 'holiday-season', 'isPayPerView' => $seasonPpv]);
            $flags['season_id'] = 'holiday-season';
        }
        DB::table($type === 'movie' ? 'movie' : 'episodes')->insert($flags);
        $device = $this->device('holiday-user', 'holiday-device', $blocked ? 'blocked' : 'inactive');
        $subscriptionId = null;
        if ($expired) {
            $subscriptionId = Subscription::create([
                'user_id' => 'holiday-user', 'plan_id' => 1,
                'start_at' => now()->subDays(31), 'end_at' => now()->subDay(), 'is_active' => false,
            ])->id;
            $device->update(['subscription_id' => $subscriptionId]);
        }
        $movies = Mockery::mock(MovieController::class);
        $watch = Mockery::mock(WatchPositionController::class);
        $ads = Mockery::mock(\App\Http\Controllers\Api\V4\AdServingController::class);
        if ($expected === 200) {
            $movies->shouldReceive('getLink')->once()->andReturn(response()->json([
                'status' => 'success', 'title' => 'Holiday', 'links' => ['url' => 'https://media.example.test/holiday.mpd'],
            ]));
            $watch->shouldReceive('getWatchPosition')->once()->andReturn(response()->json(['status' => 'success', 'watchPosition' => 0]));
            $ads->shouldReceive('serve')->andReturn(response()->json(['success' => true, 'data' => null]));
        } else {
            $movies->shouldNotReceive('getLink');
        }
        $controller = new NewStreamController(Mockery::mock(HlsFolderController::class), $movies, $watch, $ads);
        $request = Request::create('/stream/start', 'POST', [
            'user_id' => 'holiday-user', 'auth_user_id' => 'holiday-user',
            'subscription_id' => $subscriptionId, 'movie_id' => 'holiday-content',
            'type' => $type, 'platform' => 'android', 'device_type' => 'mobile',
        ]);
        $request->headers->set('Device-Token', 'holiday-device');
        $response = $controller->start($request);
        $this->assertSame($expected, $response->getStatusCode(), $response->getContent());
        $this->assertTrue((bool) DB::table($type === 'movie' ? 'movie' : 'episodes')->value('isPremium'));
        if ($expected !== 200) {
            $this->assertDatabaseCount('n_active_streams', 0);
            return;
        }
        $stream = ActiveStream::firstOrFail();
        $this->assertNull($stream->subscription_id);
        $ping = Request::create('/stream/ping', 'POST', [
            'auth_user_id' => 'holiday-user', 'auth_device_id' => 'holiday-device',
            'stream_token' => $stream->stream_token,
        ]);
        $this->assertSame(200, $controller->ping($ping)->getStatusCode());
        $this->travelTo(\Carbon\Carbon::parse('2027-01-01 00:00:00', 'Asia/Kolkata'));
        $this->assertSame(403, $controller->ping($ping)->getStatusCode());
        $this->assertGreaterThanOrEqual(400, $controller->start($request)->getStatusCode());
    }

    public static function holidayPlaybackCases(): array
    {
        return [
            ['movie', false, false, false, false, 200],
            ['movie', true, false, false, false, 200],
            ['episode', false, false, false, false, 200],
            ['episode', true, false, false, false, 200],
            ['movie', false, true, false, false, 403],
            ['episode', false, true, false, false, 403],
            ['movie', false, false, true, false, 403],
            ['episode', false, false, true, false, 403],
            ['episode', false, false, false, true, 404],
        ];
    }

    private function controller(?WatchPositionController $watchPositions = null): NewStreamController
    {
        return new NewStreamController(
            Mockery::mock(HlsFolderController::class),
            Mockery::mock(MovieController::class),
            $watchPositions ?? Mockery::mock(WatchPositionController::class),
            Mockery::mock(\App\Http\Controllers\Api\V4\AdServingController::class),
        );
    }

    private function device(string $userId, string $token, string $status = 'inactive'): Devices
    {
        return Devices::create([
            'user_id' => $userId,
            'device_name' => $token,
            'device_type' => 'mobile',
            'device_token' => $token,
            'is_owner_device' => true,
            'status' => $status,
        ]);
    }

    private function stream(Devices $device, string $token): ActiveStream
    {
        return ActiveStream::create([
            'device_id' => $device->id,
            'device_type' => $device->device_type,
            'content_type' => 'movie',
            'content_key' => 'movie-1',
            'stream_token' => $token,
            'started_at' => now(),
            'last_ping' => now()->subMinute(),
            'status' => 'active',
        ]);
    }

}
