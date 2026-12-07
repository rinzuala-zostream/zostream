<?php

namespace Tests\Feature;

use App\Models\SessionTokenModel;
use App\Services\Chat\ChatSessionRevocationService;
use App\Services\Chat\FirebaseChatStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class RevocationMemoryStore extends FirebaseChatStore
{
    public array $data = [];
    public bool $fail = false;
    public bool $failAfterWrite = false;
    public function update(array $values): void
    {
        if ($this->fail) throw new \RuntimeException('firebase unavailable');
        foreach ($values as $path => $value) data_set($this->data, str_replace('/', '.', $path), $value);
        if ($this->failAfterWrite) { $this->failAfterWrite = false; throw new \RuntimeException('firebase response lost after commit'); }
    }
    public function get(string $path): mixed { return data_get($this->data, str_replace('/', '.', $path)); }
}

final class ChatSessionRevocationServiceTest extends TestCase
{
    private RevocationMemoryStore $store;
    private ChatSessionRevocationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('chat_session_revocation_outbox');
        Schema::dropIfExists('session_tokens');
        Schema::create('session_tokens', function (Blueprint $t) {
            $t->id(); $t->string('user_id'); $t->string('device_id'); $t->string('access_token');
            $t->timestamp('access_expires_at')->nullable(); $t->string('revocation_state')->nullable();
            $t->timestamp('revoked_at')->nullable(); $t->timestamps();
        });
        Schema::create('chat_session_revocation_outbox', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('session_token_id'); $t->string('user_id'); $t->string('device_id');
            $t->string('binding'); $t->string('reason'); $t->string('status')->default('pending');
            $t->unsignedInteger('attempts')->default(0); $t->timestamp('available_at')->nullable();
            $t->text('last_error')->nullable(); $t->timestamps(); $t->unique(['session_token_id', 'binding']);
        });
        $this->store = new RevocationMemoryStore;
        $this->app->instance(FirebaseChatStore::class, $this->store);
        $this->service = new ChatSessionRevocationService($this->store);
    }

    public function test_revoke_atomically_projects_marker_and_completes_outbox(): void
    {
        $session = SessionTokenModel::create(['user_id'=>'alice','device_id'=>'dev-a','access_token'=>'a','access_expires_at'=>now()->addHour()]);
        $binding = $this->service->binding($session);
        $this->assertTrue($this->service->revoke($session));
        $this->assertNull($this->store->get("access/alice/$binding"));
        $this->assertSame('logout', $this->store->get("session_revocations/alice/$binding/reason"));
        $this->assertSame('completed', \DB::table('chat_session_revocation_outbox')->value('status'));
        $this->assertDatabaseMissing('session_tokens', ['id'=>$session->id]);
    }

    public function test_unused_sessions_logout_without_any_firebase_operation(): void
    {
        $migration = require base_path('database/migrations/2026_12_07_000001_track_session_chat_access.php');
        $migration->up();
        $session = SessionTokenModel::create(['user_id'=>'alice','device_id'=>'unused','access_token'=>'unused','access_expires_at'=>now()->addHour()]);
        $this->store->fail = true;
        $this->assertTrue($this->service->revoke($session, 'logout', false));
        $this->assertNull(SessionTokenModel::find($session->getKey()));
        $this->assertSame([], $this->store->data);
        $this->assertSame(0, \DB::table('chat_session_revocation_outbox')->count());
    }

    public function test_chat_access_is_recorded_in_sql_before_projection_and_still_requires_revocation(): void
    {
        $migration = require base_path('database/migrations/2026_12_07_000001_track_session_chat_access.php');
        $migration->up();
        $session = SessionTokenModel::create(['user_id'=>'alice','device_id'=>'used','access_token'=>'used','access_expires_at'=>now()->addHour()]);
        $this->service->recordChatAccess($session);
        $this->assertTrue($session->fresh()->chat_access_issued);
        $this->assertSame([], $this->store->data, 'Recording usage itself must be SQL only.');
        $this->assertTrue($this->service->revoke($session, 'logout', false));
        $this->assertNotNull(data_get($this->store->data, 'session_revocations.alice.'.$this->service->binding($session)));
    }

    public function test_migration_preserves_revocation_of_preexisting_grants(): void
    {
        $legacy = SessionTokenModel::create(['user_id'=>'alice','device_id'=>'legacy','access_token'=>'legacy','access_expires_at'=>now()->addHour()]);
        $migration = require base_path('database/migrations/2026_12_07_000001_track_session_chat_access.php');
        $migration->up();
        $this->assertTrue($legacy->fresh()->chat_access_issued);
        $new = SessionTokenModel::create(['user_id'=>'bob','device_id'=>'new','access_token'=>'new','access_expires_at'=>now()->addHour()]);
        $this->assertFalse($new->fresh()->chat_access_issued);
        $this->assertTrue($this->service->revoke($legacy, 'logout', false));
        $this->assertNotNull(data_get($this->store->data, 'session_revocations.alice.'.$this->service->binding($legacy)));
    }

    public function test_firebase_failure_leaves_durable_sql_pending_state(): void
    {
        $session = SessionTokenModel::create(['user_id'=>'alice','device_id'=>'dev-a','access_token'=>'a','access_expires_at'=>now()->addHour()]);
        $this->store->fail = true;
        $this->assertFalse($this->service->revoke($session));
        $this->assertSame('revoking', SessionTokenModel::find($session->id)->revocation_state);
        $this->assertSame('pending', \DB::table('chat_session_revocation_outbox')->value('status'));
    }

    public function test_duplicate_recovery_is_idempotent(): void
    {
        $session = SessionTokenModel::create(['user_id'=>'alice','device_id'=>'dev-a','access_token'=>'a','access_expires_at'=>now()->addHour()]);
        $this->assertTrue($this->service->revoke($session));
        $this->assertSame(0, $this->service->processPending());
        $this->assertSame(1, \DB::table('chat_session_revocation_outbox')->count());
    }

    public function test_pending_recovery_survives_service_restart_after_firebase_outage(): void
    {
        $session = SessionTokenModel::create(['user_id'=>'alice','device_id'=>'dev-a','access_token'=>'a','access_expires_at'=>now()->addHour()]);
        $this->store->fail = true;
        $this->assertFalse($this->service->revoke($session, 'logout', false));
        $this->store->fail = false;
        \DB::table('chat_session_revocation_outbox')->update(['available_at' => now()]);
        $restarted = app(ChatSessionRevocationService::class);
        $this->assertSame(1, $restarted->processPending());
        $this->assertSame('completed', \DB::table('chat_session_revocation_outbox')->value('status'));
        $this->assertSame('logout', $this->store->get('session_revocations/alice/'.$this->service->binding($session).'/reason'));
    }

    public function test_lost_firebase_success_is_recovered_idempotently(): void
    {
        $session = SessionTokenModel::create(['user_id'=>'alice','device_id'=>'dev-a','access_token'=>'a','access_expires_at'=>now()->addHour()]);
        $this->store->failAfterWrite = true;
        $this->assertFalse($this->service->revoke($session, 'logout', false));
        $this->assertSame('pending', \DB::table('chat_session_revocation_outbox')->value('status'));
        \DB::table('chat_session_revocation_outbox')->update(['available_at' => now()]);
        $this->assertSame(1, $this->service->processPending());
        $this->assertSame('completed', \DB::table('chat_session_revocation_outbox')->value('status'));
        $this->assertSame(0, $this->service->processPending());
    }
}
