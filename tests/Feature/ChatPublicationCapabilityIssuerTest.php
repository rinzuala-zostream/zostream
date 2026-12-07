<?php

namespace Tests\Feature;

use App\Models\New\Devices;
use App\Models\SessionTokenModel;
use App\Services\Chat\ChatPublicationCapabilityIssuer;
use App\Services\Chat\ChatService;
use App\Services\Chat\FirebaseChatStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class CapabilityMemoryStore extends FirebaseChatStore
{
    public array $data = [];
    public array $writes = [];

    public function get(string $path): mixed { return data_get($this->data, str_replace('/', '.', $path)); }
    public function update(array $values): void {
        foreach ($values as $path => $value) {
            $this->writes[$path] = $value;
            data_set($this->data, str_replace('/', '.', $path), $value);
        }
    }
}

class ChatPublicationCapabilityIssuerTest extends TestCase
{
    private CapabilityMemoryStore $store;
    private SessionTokenModel $session;
    private ChatPublicationCapabilityIssuer $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('n_devices');
        Schema::dropIfExists('chat_session_revocation_outbox');
        Schema::dropIfExists('session_tokens');
        Schema::dropIfExists('user');
        config(['services.chat.publication_capabilities_enabled' => false]);
        Schema::create('user', function (Blueprint $t) { $t->id('num'); $t->string('uid'); $t->string('name'); });
        Schema::create('session_tokens', function (Blueprint $t) {
            $t->id(); $t->string('user_id'); $t->string('device_id'); $t->string('access_token');
            $t->timestamp('access_expires_at'); $t->string('revocation_state')->nullable(); $t->timestamp('revoked_at')->nullable(); $t->timestamps();
        });
        Schema::create('chat_session_revocation_outbox', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('session_token_id'); $t->string('user_id'); $t->string('device_id');
            $t->string('binding'); $t->string('reason'); $t->string('status')->default('pending');
            $t->unsignedInteger('attempts')->default(0); $t->timestamp('available_at')->nullable(); $t->text('last_error')->nullable(); $t->timestamps();
        });
        Schema::create('n_devices', function (Blueprint $t) {
            $t->id(); $t->string('user_id'); $t->string('device_token'); $t->string('status')->nullable();
            $t->string('device_name')->nullable(); $t->string('device_type')->nullable(); $t->string('platform')->nullable();
            $t->boolean('is_owner_device')->default(true); $t->timestamp('last_activity')->nullable(); $t->timestamps();
        });
        $this->store = new CapabilityMemoryStore;
        $this->store->data = ['rooms' => ['room-1' => [
            'state' => ['active' => true, 'can_send' => true, 'room_type' => 'global'],
            'members' => ['alice' => ['active' => true, 'can_send' => true]],
        ]]];
        $this->app->instance(FirebaseChatStore::class, $this->store);
        $this->session = SessionTokenModel::create(['user_id' => 'alice', 'device_id' => 'dev-a', 'access_token' => 'x', 'access_expires_at' => now()->addHour()]);
        Devices::create(['user_id' => 'alice', 'device_token' => 'dev-a', 'status' => 'active']);
        $this->issuer = new ChatPublicationCapabilityIssuer(new ChatService($this->store));
        config(['services.chat.publication_capabilities_enabled' => true]);
    }

    public function test_disabled_by_default(): void
    {
        config(['services.chat.publication_capabilities_enabled' => false]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->issuer->issue($this->session, 'alice', 'room-1');
    }

    public function test_valid_issue_binds_identity_session_room_operation_and_expiry(): void
    {
        $cap = $this->issuer->issue($this->session, 'alice', 'room-1');
        $this->assertStringStartsWith('cp-', $cap['publisher']);
        $this->assertSame(['actor'=>'alice','room'=>'room-1','operation'=>'create','revoked'=>false], array_intersect_key($cap, array_flip(['actor','room','operation','revoked'])));
        $this->assertLessThanOrEqual($this->session->access_expires_at->valueOf(), $cap['expires_at']);
        $this->assertSame($cap, $this->store->get('publication_capabilities/'.$cap['publisher']));
    }

    public function test_identity_session_device_and_authorization_failures_write_nothing(): void
    {
        $cases = [
            ['forged_actor', fn () => $this->issuer->issue($this->session, 'bob', 'room-1')],
            ['deleted_session', fn () => tap($this->session->delete(), fn () => $this->issuer->issue($this->session, 'alice', 'room-1'))],
            ['expired_session', fn () => tap($this->session->update(['access_expires_at'=>now()->subMinute()]), fn () => $this->issuer->issue($this->session->fresh(), 'alice', 'room-1'))],
            ['invalid_device', fn () => tap($this->session->update(['device_id'=>'missing']), fn () => $this->issuer->issue($this->session->fresh(), 'alice', 'room-1'))],
            ['revoked_device', fn () => tap(Devices::query()->update(['status'=>'blocked']), fn () => $this->issuer->issue($this->session, 'alice', 'room-1'))],
            ['unauthorized_room', fn () => $this->issuer->issue($this->session, 'alice', 'room-2')],
            ['removed_membership', fn () => tap($this->store->data['rooms']['room-1']['members']['alice']['active']=false, fn () => $this->issuer->issue($this->session, 'alice', 'room-1'))],
            ['missing_send_permission', fn () => tap($this->store->data['rooms']['room-1']['members']['alice']['can_send']=false, fn () => $this->issuer->issue($this->session, 'alice', 'room-1'))],
            ['blocked', fn () => tap($this->store->data['rooms']['room-1']['blocked']['alice']=true, fn () => $this->issuer->issue($this->session, 'alice', 'room-1'))],
            ['banned', fn () => tap($this->store->data['rooms']['room-1']['banned']['alice']=true, fn () => $this->issuer->issue($this->session, 'alice', 'room-1'))],
            ['closed_room', fn () => tap($this->store->data['rooms']['room-1']['state']['active']=false, fn () => $this->issuer->issue($this->session, 'alice', 'room-1'))],
            ['unsupported_operation', fn () => $this->issuer->issue($this->session, 'alice', 'room-1', 'edit')],
            ['invalid_path', fn () => $this->issuer->issue($this->session, 'alice', '../room')],
        ];
        foreach ($cases as [$name, $call]) {
            $failed = false;
            try { $call(); } catch (\Throwable $e) { $failed = true; }
            $this->assertTrue($failed, $name.' unexpectedly issued');
        }
        $this->assertSame([], $this->store->writes);
    }

    public function test_private_expiry_watch_together_exception_and_expiry_bound(): void
    {
        $this->store->data['rooms']['room-1']['state'] += ['room_type'=>'invite','expires_at'=>now()->subMinute()->valueOf(),'watch_active'=>true];
        $this->session->update(['access_expires_at'=>now()->addSeconds(10)]);
        $cap = $this->issuer->issue($this->session->fresh(), 'alice', 'room-1');
        $this->assertLessThanOrEqual($this->session->fresh()->access_expires_at->valueOf(), $cap['expires_at']);
    }

    public function test_revoke_requires_same_actor_and_session_and_cannot_revive(): void
    {
        $cap = $this->issuer->issue($this->session, 'alice', 'room-1');
        $otherSession = SessionTokenModel::create(['user_id' => 'alice', 'device_id' => 'dev-a', 'access_token' => 'y', 'access_expires_at' => now()->addHour()]);
        $crossSessionRejected = false;
        try { $this->issuer->revoke($otherSession, 'alice', $cap['publisher']); } catch (\Throwable) { $crossSessionRejected = true; }
        $this->assertTrue($crossSessionRejected);
        $this->issuer->revoke($this->session, 'alice', $cap['publisher']);
        $this->assertTrue($this->store->get('publication_capabilities/'.$cap['publisher'])['revoked']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->issuer->revoke($this->session, 'bob', $cap['publisher']);
    }

    public function test_publisher_ids_are_unique_and_path_safe(): void
    {
        $a = $this->issuer->issue($this->session, 'alice', 'room-1');
        $b = $this->issuer->issue($this->session, 'alice', 'room-1');
        $this->assertNotSame($a['publisher'], $b['publisher']);
        $this->assertMatchesRegularExpression('/^cp-[a-f0-9]{40}$/', $a['publisher']);
    }
}
