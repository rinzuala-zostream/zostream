<?php

namespace Tests\Feature;

use App\Http\Controllers\FCMNotificationController;
use App\Jobs\DeliverChatPush;
use App\Models\SessionTokenModel;
use App\Services\Chat\ChatService;
use App\Services\Chat\FirebaseChatStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MemoryChatStore extends FirebaseChatStore
{
    public array $data = [];

    public array $gets = [];

    public array $queries = [];

    public array $readBatches = [];

    public array $writtenPaths = [];

    public array $writtenValues = [];

    public int $updateCalls = 0;

    public int $cursorTransactions = 0;

    private int $cursor = 0;

    public function get(string $path): mixed
    {
        $this->gets[] = $path;

        return data_get($this->data, str_replace('/', '.', $path));
    }

    public function childKeys(string $path): array
    {
        return array_map('strval', array_keys(data_get($this->data, str_replace('/', '.', $path)) ?? []));
    }

    public function getMany(array $paths): array
    {
        $this->readBatches[] = $paths;

        return array_map(fn (string $path) => $this->get($path), $paths);
    }

    public function update(array $values): void
    {
        $this->updateCalls++;
        foreach ($values as $path => $value) {
            $this->writtenPaths[] = $path;
            $this->writtenValues[$path] = $value;
            $path = str_replace('/', '.', $path);
            if ($value === null) {
                \Illuminate\Support\Arr::forget($this->data, $path);
            } else {
                data_set($this->data, $path, $value);
            }
        }
    }

    public function nextCursor(): int
    {
        $this->cursorTransactions++;
        return $this->cursor = max(now()->valueOf() * 1000, $this->cursor + 1);
    }

    public function customToken(string $uid, array $claims): string
    {
        return json_encode(compact('uid', 'claims'));
    }

    public function query(string $path, string $order = 'cursor', int|string|null $start = null, int|string|null $end = null, ?int $limit = null, bool $first = false): array
    {
        $this->queries[] = compact('path', 'order', 'start', 'end', 'limit', 'first');
        $items = $this->get($path) ?? [];
        $value = fn ($r, $key) => match ($order) {
            '$key' => (string) $key, '$value' => $r, default => $r[$order] ?? null
        };
        $items = array_filter($items, fn ($r, $k) => ($start === null || $value($r, $k) >= ($order === '$key' ? self::key($start) : $start)) && ($end === null || $value($r, $k) <= ($order === '$key' ? self::key($end) : $end)), ARRAY_FILTER_USE_BOTH);
        uksort($items, fn ($a, $b) => $value($items[$a], $a) <=> $value($items[$b], $b));

        return $limit === null ? $items : array_slice($items, $first ? 0 : -$limit, $limit, true);
    }
}

class ChatApiTest extends TestCase
{
    private MemoryChatStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Bus::fake();
        config(['cache.default' => 'array', 'services.admin_qr.allowed_uids' => [], 'services.admin_whatsapp.allowed_numbers' => []]);
        Schema::create('user', function (Blueprint $t) {
            $t->id('num');
            $t->string('uid');
            $t->string('name');
            $t->string('auth_phone')->nullable();
            $t->string('country_code')->default('+91');
            $t->string('token')->nullable();
        });
        Schema::create('admin_users', function (Blueprint $t) {
            $t->id();
            $t->string('admin_uid');
        });
        Schema::create('session_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('user_id');
            $t->string('device_id');
            $t->string('access_token');
            $t->string('refresh_token')->nullable();
            $t->timestamp('access_expires_at');
            $t->timestamps();
        });
        Schema::create('movie', function (Blueprint $t) {
            $t->id('num');
            $t->string('id');
            $t->string('title');
            $t->string('poster')->nullable();
            $t->boolean('isEnable');
            $t->boolean('isChildMode')->default(false);
            $t->boolean('isAgeRestricted')->default(false);
            $t->string('status')->default('Published');
        });
        Schema::create('episodes', function (Blueprint $t) {
            $t->id('num');
            $t->string('id');
            $t->string('title');
            $t->boolean('is_active')->default(true);
            $t->string('status')->default('Published');
        });
        foreach (['alice', 'bob', 'eve'] as $i => $uid) {
            DB::table('user')->insert(['uid' => $uid, 'name' => ucfirst($uid), 'auth_phone' => '987654321'.$i, 'token' => 'fcm-'.$uid]);
            DB::table('session_tokens')->insert(['user_id' => $uid, 'device_id' => 'device-'.$uid, 'access_token' => SessionTokenModel::digest('token-'.$uid), 'access_expires_at' => now()->addHour()]);
        }
        $this->store = new MemoryChatStore;
        $this->app->instance(FirebaseChatStore::class, $this->store);
    }

    private function asUser(string $uid): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer token-'.$uid, 'Device-Token' => 'device-'.$uid, 'X-Chat-Protocol' => 'rtdb-2']);
    }

    private function join(string $uid): void
    {
        $this->asUser($uid)->postJson('/api/v2/chat/rooms/join', ['type' => 'global'])->assertOk()->assertJsonPath('data.firebase_realtime', true);
    }

    private function send(string $uid, string $room = 'global', array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->asUser($uid)->postJson("/api/v2/chat/rooms/$room/messages", array_merge(['room_id' => $room, 'body' => 'Hello', 'request_id' => (string) Str::uuid()], $extra));
    }

    public function test_send_preflight_remains_fresh_and_authorizes_before_returning_a_duplicate(): void
    {
        $this->join('alice');
        $request = (string) Str::uuid();
        $this->store->readBatches = [];
        $message = $this->send('alice', extra: ['request_id' => $request])->assertCreated()->json('data.id');
        $this->assertSame([[
            'state' => 'rooms/global/state',
            'member' => 'rooms/global/members/alice',
            'request' => "room_requests/global/alice/$request",
        ]], $this->store->readBatches);
        $this->send('alice', extra: ['request_id' => $request])->assertCreated()->assertJsonPath('data.id', $message);
        $this->send('alice', extra: ['request_id' => $request, 'room_id' => 'movie-other'])->assertUnprocessable();
        $writes = $this->store->updateCalls;
        $transactions = $this->store->cursorTransactions;
        $this->store->data['rooms']['global']['members']['alice']['active'] = false;
        $this->send('alice', extra: ['request_id' => $request])->assertForbidden();
        $this->store->data['rooms']['global']['members']['alice']['active'] = true;
        $this->store->data['rooms']['global']['members']['alice']['can_send'] = false;
        $this->send('alice', extra: ['request_id' => $request])->assertForbidden();
        $this->store->data['rooms']['global']['members']['alice']['can_send'] = true;
        $this->store->data['rooms']['global']['state']['can_send'] = false;
        $this->send('alice', extra: ['request_id' => $request])->assertForbidden();
        $this->store->data['rooms']['global']['state']['active'] = false;
        $this->send('alice', extra: ['request_id' => $request])->assertStatus(410);
        unset($this->store->data['rooms']['global']['state']);
        $this->send('alice', extra: ['request_id' => $request])->assertNotFound();
        $this->assertSame($writes, $this->store->updateCalls);
        $this->assertSame($transactions, $this->store->cursorTransactions);
        $this->assertCount(8, $this->store->readBatches);
    }

    public function test_shared_change_stream_dual_mode_and_gated_fanout_costs(): void
    {
        $sizes = [2, 20, 100, 1000, 6000];
        $modes = [
            'legacy' => [false, false],
            'dual' => [true, false],
            'shared_only' => [true, true],
        ];
        $measurements = [];

        foreach ($modes as $mode => [$shared, $sharedOnly]) {
            config([
                'services.chat.shared_room_events_enabled' => $shared,
                'services.chat.shared_room_events_only' => $sharedOnly,
                'services.chat.shared_room_events_compatibility_verified' => $sharedOnly,
                'services.chat.shared_room_events_publication_safe' => $shared,
                'services.chat.realtime_unread_enabled' => true,
            ]);
            foreach ($sizes as $size) {
                $members = ['alice' => ['active' => true, 'can_send' => true]];
                for ($i = 1; $i < $size; $i++) {
                    $member = $i === 1 ? 'bob' : 'member-'.$i;
                    $members[$member] = ['active' => true, 'can_send' => true];
                }
                $this->store->data = ['rooms' => ['global' => [
                    'state' => ['active' => true, 'can_send' => true, 'room_type' => 'global', 'sync_cursor' => 0],
                    'members' => $members,
                ]]];
                $this->store->gets = [];
                $this->store->writtenPaths = [];
                $this->store->writtenValues = [];
                $this->store->updateCalls = 0;
                $this->store->cursorTransactions = 0;
                DB::flushQueryLog();
                DB::enableQueryLog();

                $this->send('alice')->assertCreated();

                $legacyWrites = count(array_filter($this->store->writtenPaths, fn ($path) =>
                    str_starts_with($path, 'user_sync_events/') || str_starts_with($path, 'user_account_events/')));
                $sharedWrites = count(array_filter($this->store->writtenPaths, fn ($path) =>
                    str_starts_with($path, 'rooms/global/change_events/')));
                $fullMemberReads = count(array_filter($this->store->gets, fn ($path) => $path === 'rooms/global/members'));
                $sharedPath = 'rooms/global/change_events/'.FirebaseChatStore::key((int) (data_get($this->store->data, 'rooms.global.state.sync_cursor') ?? 0));
                $sharedPayload = $this->store->writtenValues[$sharedPath] ?? null;
                $measurements[$mode][$size] = [
                    'total_rtdb_leaf_writes' => count($this->store->writtenPaths),
                    'shared_event_payload_bytes' => $sharedPayload === null ? 0 : strlen(json_encode($sharedPayload, JSON_UNESCAPED_SLASHES)),
                    'legacy_event_leaves' => $legacyWrites,
                    'shared_event_leaves' => $sharedWrites,
                    'full_member_reads' => $fullMemberReads,
                    'firebase_get_calls' => count($this->store->gets),
                    'firebase_update_calls' => $this->store->updateCalls,
                    'global_cursor_transactions' => $this->store->cursorTransactions,
                    'sql_queries' => count(DB::getQueryLog()),
                ];
                DB::disableQueryLog();

                $this->assertSame($sharedOnly ? 0 : 2 * $size, $legacyWrites, "$mode legacy fanout at size $size");
                $this->assertSame($shared ? 1 : 0, $sharedWrites, "$mode shared event at size $size");
                $this->assertSame($sharedOnly ? 0 : 1, $fullMemberReads, "$mode member collection read at size $size");
                if ($shared) {
                    $event = $this->store->get('rooms/global/change_events/'.FirebaseChatStore::key((int) $this->store->get('rooms/global/state/sync_cursor')));
                    $this->assertNotNull($event);
                    $this->assertArrayNotHasKey('body', $event);
                    $this->assertArrayNotHasKey('sender_name', $event);
                    $this->assertTrue(isset($this->store->get('rooms/global/state')['change_event_cursor']));
                }
                if ($size === 2 && $shared && ! $sharedOnly) {
                    $knownMessageId = (string) data_get($this->store->data, 'rooms.global.last_message_id');
                    $this->store->queries = [];
                    $this->asUser('alice')->getJson('/api/v2/chat/rooms/global/sync?cursor=0')->assertOk()
                        ->assertJsonPath('data.events.0.kind', 'created');
                    $this->assertSame('rooms/global/change_events', $this->store->queries[0]['path']);
                    $this->store->queries = [];
                    $knownResponse = $this->asUser('alice')->withHeader('X-Chat-Protocol', 'rtdb-2')
                        ->getJson('/api/v2/chat/rooms/global/sync?cursor=0&known_message_ids='.$knownMessageId)->assertOk();
                    $knownEvent = $knownResponse->json('data.events.0');
                    $this->assertSame('created', $knownEvent['kind']);
                    $this->assertArrayNotHasKey('message', $knownEvent);
                    $this->store->queries = [];
                    $legacySync = $this->asUser('bob')->withHeader('X-Chat-Protocol', 'legacy')
                        ->getJson('/api/v2/chat/rooms/global/sync?cursor=0')->assertOk();
                    $legacySync->assertJsonPath('data.events.0.kind', 'created');
                    $this->assertSame('user_sync_events/bob/global', $this->store->queries[0]['path']);
                }
            }
        }

        // The feature switches do not change SQL identity/authentication work;
        // member cardinality lives in RTDB and the shared-only path avoids its full read.
        $this->assertSame(1, count(array_unique(array_column($measurements['shared_only'], 'sql_queries'))));
        fwrite(STDERR, "CHAT_SEND_OPERATION_MATRIX ".json_encode($measurements, JSON_THROW_ON_ERROR).PHP_EOL);
    }

    public function test_shared_room_stream_orders_message_reaction_and_pin_revisions_without_bodies(): void
    {
        config([
            'services.chat.shared_room_events_enabled' => true,
            'services.chat.shared_room_events_only' => false,
            'services.chat.shared_room_events_publication_safe' => true,
        ]);
        DB::table('admin_users')->insert(['admin_uid' => 'alice']);
        $this->join('alice');
        $this->join('bob');
        $id = $this->send('alice')->assertCreated()->json('data.id');
        $this->asUser('bob')->postJson("/api/v2/chat/rooms/global/messages/$id/reactions", ['emoji' => '🔥', 'active' => true])->assertOk();
        $this->asUser('alice')->postJson("/api/v2/chat/rooms/global/messages/$id/pin")->assertOk();

        $events = array_values($this->store->data['rooms']['global']['change_events']);
        $this->assertCount(3, $events);
        $this->assertSame(['created', 'reactions', 'pins'], array_column($events, 'kind'));
        $this->assertSame([$id, $id, $id], array_column($events, 'message_id'));
        $this->assertSame([1, 2, 3], array_column($events, 'sequence'));
        foreach ($events as $event) {
            $this->assertArrayNotHasKey('body', $event);
            $this->assertArrayNotHasKey('sender_name', $event);
        }
        $this->assertSame(3, count($this->store->data['user_sync_events']['bob']['global']));
    }

    public function test_shared_only_requires_compatibility_attestation_and_upgraded_sync_recovers_across_rollback(): void
    {
        config([
            'services.chat.shared_room_events_enabled' => true,
            'services.chat.shared_room_events_only' => true,
            'services.chat.shared_room_events_compatibility_verified' => false,
            'services.chat.shared_room_events_publication_safe' => true,
        ]);
        $this->join('alice');
        $this->join('bob');
        $this->send('alice')->assertCreated();
        $this->assertCount(1, $this->store->data['user_sync_events']['bob']['global']);

        config([
            'services.chat.shared_room_events_compatibility_verified' => true,
            'services.chat.shared_room_events_publication_safe' => true,
        ]);
        $this->send('alice')->assertCreated();
        $this->assertCount(2, $this->store->data['rooms']['global']['change_events']);
        $this->assertCount(1, $this->store->data['user_sync_events']['bob']['global']);

        // Roll back without deleting shared history; subsequent legacy fanout resumes.
        config([
            'services.chat.shared_room_events_enabled' => false,
            'services.chat.shared_room_events_only' => false,
        ]);
        $this->send('alice')->assertCreated();
        $this->assertCount(2, $this->store->data['user_sync_events']['bob']['global']);
        $upgraded = $this->asUser('bob')->withHeader('X-Chat-Protocol', 'rtdb-2')
            ->getJson('/api/v2/chat/rooms/global/sync?cursor=0')->assertOk();
        $this->assertCount(3, $upgraded->json('data.events'));
        $legacy = $this->asUser('bob')->withHeader('X-Chat-Protocol', 'legacy')
            ->getJson('/api/v2/chat/rooms/global/sync?cursor=0')->assertStatus(409);
        $barrier = (int) data_get($this->store->data, 'rooms.global.state.shared_only_through_cursor');
        $legacyAfterBarrier = $this->asUser('bob')->withHeader('X-Chat-Protocol', 'legacy')
            ->getJson('/api/v2/chat/rooms/global/sync?cursor='.$barrier)->assertOk();
        $this->assertCount(1, $legacyAfterBarrier->json('data.events'));
    }

    public function test_unread_index_backfills_legacy_history_once_and_keeps_exact_counts(): void
    {
        $updates = [];
        for ($id = 1; $id <= 250; $id++) {
            $updates["rooms/global/messages/$id"] = ['id' => (string) $id, 'cursor' => $id,
                'sender_id' => $id % 2 ? 'alice' : 'bob', 'deleted' => $id === 1,
                'body' => str_repeat('Legacy message body ', 100)];
        }
        $updates['rooms/global/last_message_id'] = '250';
        $this->store->update($updates);
        $this->join('alice');
        $this->join('bob');
        $this->store->queries = [];
        $this->asUser('bob')->getJson('/api/v2/chat/unread')->assertOk()
            ->assertJsonPath('data.total_unread', 124)->assertJsonPath('data.rooms.0.first_unread_id', '3');
        $this->assertNotEmpty($this->store->queries);
        foreach ($this->store->queries as $query) {
            $this->assertNotSame('rooms/global/messages', $query['path'], 'Warm unread queries must not download message bodies.');
            if (str_starts_with($query['path'], 'room_message_index/')) {
                $this->assertSame(100, $query['limit']);
            }
        }
        $this->store->queries = [];
        $this->getJson('/api/v2/chat/unread')->assertOk()->assertJsonPath('data.total_unread', 124);
        $this->assertEmpty(array_filter($this->store->queries, fn ($q) => str_starts_with($q['path'], 'room_message_index/')));
        $this->assertSame(['sender_id' => 'alice', 'deleted' => true], $this->store->get('room_message_index/global/'.FirebaseChatStore::key(1)));

        $message = $this->send('alice')->assertCreated()->json('data.id');
        $this->asUser('bob')->getJson('/api/v2/chat/unread')->assertOk()->assertJsonPath('data.total_unread', 125);
        $this->postJson('/api/v2/chat/rooms/global/read', ['message_id' => '100'])->assertOk()
            ->assertJsonPath('data.badge.unread_count', 76)->assertJsonPath('data.badge.first_unread_id', '101');
        $this->postJson('/api/v2/chat/rooms/global/read', ['message_id' => $message])->assertOk()
            ->assertJsonPath('data.badge.unread_count', 0)->assertJsonPath('data.badge.first_unread_id', null);
        // Cached unread data never bypasses the current access check.
        $this->store->update(['rooms/global/members/bob/active' => false]);
        $this->getJson('/api/v2/chat/unread')->assertOk()->assertJsonPath('data.rooms', []);
    }

    public function test_realtime_unread_contract_publishes_room_scoped_body_free_events_after_baseline(): void
    {
        config(['services.chat.realtime_unread_enabled' => true]);
        $this->join('alice');
        $this->join('bob');
        $this->send('alice')->assertCreated();

        $summary = $this->asUser('bob')->getJson('/api/v2/chat/unread')->assertOk()
            ->assertJsonPath('data.firebase_realtime', true)
            ->assertJsonPath('data.unread_protocol', 1)
            ->assertJsonPath('data.rooms.0.unread_count', 1)
            ->assertJsonPath('data.rooms.0.event_cursor', '1')
            ->assertJsonPath('data.rooms.0.read_cursor', '0')
            ->assertJsonPath('data.rooms.0.metadata_path', 'chat_v1/rooms/global/unread_events')
            ->assertJsonPath('data.rooms.0.read_state_path', 'chat_v1/unread_state/bob/global')
            ->assertJsonPath('data.user_rooms_path', 'chat_v1/user_rooms/bob');

        $event = $this->store->get('rooms/global/unread_events/'.FirebaseChatStore::key(1));
        $this->assertSame(['cursor', 'message_id', 'sender_id', 'kind', 'deleted'], array_keys($event));
        $this->assertSame(['cursor' => 1, 'message_id' => $event['message_id'], 'sender_id' => 'alice', 'kind' => 'created', 'deleted' => false], $event);
        $this->assertArrayNotHasKey('body', $event);
        $this->assertSame(1, $this->store->get('unread_state/bob/global')['unread_count']);

        // A message published after the baseline has the next room-local
        // sequence even though the global message cursor is not contiguous.
        $this->send('alice')->assertCreated();
        $this->assertSame(2, $this->store->get('rooms/global/state/unread_event_cursor'));
        $this->assertSame(2, $this->store->get('rooms/global/unread_events/'.FirebaseChatStore::key(2))['cursor']);
        $this->asUser('bob')->getJson('/api/v2/chat/unread')->assertOk()
            ->assertJsonPath('data.rooms.0.event_cursor', '2')
            ->assertJsonPath('data.rooms.0.unread_count', 2);
    }

    public function test_realtime_read_state_is_monotonic_and_multi_device_visible(): void
    {
        config(['services.chat.realtime_unread_enabled' => true]);
        $this->join('alice');
        $this->join('bob');
        $first = $this->send('alice')->assertCreated()->json('data.id');
        $second = $this->send('alice')->assertCreated()->json('data.id');
        $this->asUser('bob')->getJson('/api/v2/chat/unread')->assertOk();

        $this->asUser('bob')->postJson('/api/v2/chat/rooms/global/read', ['message_id' => $second])
            ->assertOk()->assertJsonPath('data.badge.unread_count', 0)
            ->assertJsonPath('data.badge.event_cursor', '2');
        $state = $this->store->get('unread_state/bob/global');
        $this->assertSame((int) $second, $state['read_cursor']);
        $this->assertSame(0, $state['unread_count']);
        $this->assertSame(2, $state['event_cursor']);
        $revision = $state['revision'];
        $readAt = $state['read_at'];

        $this->asUser('bob')->postJson('/api/v2/chat/rooms/global/read', ['message_id' => $first])->assertOk();
        $state = $this->store->get('unread_state/bob/global');
        $this->assertSame((int) $second, $state['read_cursor'], 'An older device acknowledgement cannot lower the read cursor.');
        $this->assertSame($readAt, $state['read_at']);
        $this->assertGreaterThan($revision, $state['revision']);
    }

    public function test_chat_token_records_usage_before_granting_firebase_access(): void
    {
        Schema::table('session_tokens', function (Blueprint $table): void {
            $table->boolean('chat_access_issued')->default(false);
        });
        $this->asUser('alice')->postJson('/api/v2/chat/firebase/token')->assertOk();
        $this->assertTrue(SessionTokenModel::where('user_id', 'alice')->first()->chat_access_issued);
        $this->assertFalse(SessionTokenModel::where('user_id', 'bob')->first()->chat_access_issued);
    }

    public function test_publication_notification_jobs_dispatch_pushes_without_scheduled_scans(): void
    {
        $this->store->update([
            'rooms/private/state' => ['room_type' => 'invite'],
            'rooms/private/members/alice' => ['active' => true],
            'rooms/private/members/bob' => ['active' => true],
            'rooms/private/messages/7' => ['sender_name' => 'Alice', 'body' => 'Hello'],
            'publication_outbox/private/7' => ['status' => 'pending', 'sender_id' => 'alice'],
        ]);
        $job = new \App\Jobs\PromoteChatPublication('private', '7');
        $job->handle(app(ChatService::class));
        $job->handle(app(ChatService::class));
        \Illuminate\Support\Facades\Bus::assertDispatchedTimes(DeliverChatPush::class, 1);
        $this->assertSame('queued', $this->store->get('publication_outbox/private/7/status'));
        $this->assertNotContains('publication_outbox', $this->store->gets);
    }

    public function test_realtime_unread_feature_gate_preserves_legacy_contract(): void
    {
        config(['services.chat.realtime_unread_enabled' => true]);
        $this->join('alice');
        $this->withHeaders(['Authorization' => 'Bearer token-alice', 'Device-Token' => 'device-alice', 'X-Chat-Protocol' => 'legacy'])
            ->getJson('/api/v2/chat/unread')->assertOk()
            ->assertJsonPath('data.firebase_realtime', false)
            ->assertJsonPath('data.unread_protocol', 0)
            ->assertJsonMissingPath('data.user_rooms_path')
            ->assertJsonMissingPath('data.rooms.0.metadata_path');
        $this->assertNull($this->store->get('unread_state/alice/global'));
    }

    public function test_unread_index_backfill_resumes_after_the_last_committed_batch(): void
    {
        $this->store->update([
            'room_message_index_progress/legacy' => ['after' => 100, 'through' => 101],
            'room_message_index/legacy/'.FirebaseChatStore::key(100) => ['sender_id' => 'alice', 'deleted' => false],
            'rooms/legacy/messages/101' => ['id' => '101', 'cursor' => 101, 'sender_id' => 'alice'],
        ]);
        $this->artisan('chat:index-messages legacy')->assertSuccessful();
        $this->assertTrue($this->store->get('room_message_index_ready/legacy'));
        $this->assertNull($this->store->get('room_message_index_progress/legacy'));
        $this->assertNotNull($this->store->get('room_message_index/legacy/'.FirebaseChatStore::key(101)));
        $queries = array_values(array_filter($this->store->queries, fn ($q) => $q['path'] === 'rooms/legacy/messages'));
        $this->assertCount(1, $queries);
        $this->assertSame(101, $queries[0]['start']);
        $this->assertSame(101, $queries[0]['end']);
    }

    public function test_heartbeats_share_online_count_scan_but_write_visibility_immediately(): void
    {
        $this->join('alice');
        $this->join('bob');
        $path = '/api/v2/chat/rooms/global/heartbeat';
        $this->asUser('alice')->postJson($path, ['visible' => true, 'visibility_id' => 'phone'])->assertOk()->assertJsonPath('data.online_count', 1);
        $this->store->gets = [];
        $this->asUser('bob')->postJson($path, ['visible' => true, 'chat_visible' => true, 'visibility_id' => 'phone'])->assertOk()->assertJsonPath('data.online_count', 1);
        $this->assertNotContains('room_presence/global', $this->store->gets);
        $this->assertTrue(array_values($this->store->get('room_presence/global/bob'))[0]['chat_visible']);
        $this->travel(6)->seconds();
        $this->postJson($path, ['visible' => true, 'visibility_id' => 'phone', 'visibility_sequence' => 1])->assertOk()->assertJsonPath('data.online_count', 2);
        $this->travel(91)->seconds();
        $this->asUser('alice')->postJson($path, ['visible' => true, 'visibility_id' => 'phone', 'visibility_sequence' => 1])->assertOk()->assertJsonPath('data.online_count', 1);
        $this->store->update(['rooms/global/members/bob/active' => false]);
        $this->asUser('bob')->postJson($path, ['visible' => true])->assertForbidden();
    }

    public function test_authentication_and_server_owned_sender_permissions(): void
    {
        $this->getJson('/api/v2/chat/unread')->assertUnauthorized();
        $this->join('alice');
        $this->send('eve')->assertForbidden();
        $this->send('alice', extra: ['user_id' => 'eve', 'sender_id' => 'eve'])->assertCreated()->assertJsonPath('data.user_id', 'alice');
        $this->store->update(['rooms/global/members/alice/can_send' => false]);
        $this->send('alice')->assertForbidden();
        $this->store->update(['rooms/global/members/alice/active' => false]);
        $this->asUser('alice')->postJson('/api/v2/chat/rooms/join', ['type' => 'global'])->assertForbidden();
    }

    public function test_idempotent_send_live_projection_new_member_history_and_read_badge(): void
    {
        $this->join('alice');
        $request = (string) Str::uuid();
        $this->store->gets = [];
        $id = $this->send('alice', extra: ['request_id' => $request])->assertCreated()->json('data.id');
        $this->assertSame(1, count(array_filter($this->store->gets, fn ($path) => $path === 'rooms/global/state')));
        $this->assertSame(1, count(array_filter($this->store->gets, fn ($path) => $path === 'rooms/global/members/alice')));
        $this->send('alice', extra: ['request_id' => $request])->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertCount(1, $this->store->get('rooms/global/messages'));
        $this->assertEmpty($this->store->get('push_outbox'));
        $this->join('bob');
        $this->assertNull($this->store->get("user_messages/bob/global/$id"), 'Joining must not prefetch unread history.');
        $this->asUser('bob')->getJson('/api/v2/chat/rooms/global/messages')->assertOk()->assertJsonPath('data.messages.0.id', $id);
        $snapshot = $this->getJson('/api/v2/chat/unread')->assertOk()->assertJsonPath('data.total_unread', 1)->json('data.event_cursor');
        $read = $this->postJson('/api/v2/chat/rooms/global/read', ['message_id' => $id])->assertOk()->assertJsonPath('data.badge.unread_count', 0)->assertJsonPath('data.badge.read_through', $id);
        $this->assertGreaterThan((int) $snapshot, (int) $read->json('data.badge.snapshot_cursor'));
        $this->store->update(['rooms/global/state/active' => false]);
        $this->getJson('/api/v2/chat/rooms/global/messages')->assertGone();
    }

    public function test_committed_send_survives_queue_failure_and_retry_is_idempotent(): void
    {
        $room = $this->privateRoom();
        \Illuminate\Support\Facades\Bus::shouldReceive('dispatch')->once()
            ->andThrow(new \RuntimeException('Queue temporarily unavailable'));
        $request = (string) Str::uuid();
        $id = $this->send('alice', $room, ['request_id' => $request])->assertCreated()->json('data.id');
        $this->send('alice', $room, ['request_id' => $request])->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertCount(1, $this->store->get("rooms/$room/messages"));
        $items = $this->store->get('push_outbox');
        $this->assertCount(1, $items);
        $this->assertSame('pending', array_values($items)[0]['status']);
    }

    public function test_push_is_queued_instead_of_executed_after_response(): void
    {
        config(['queue.default' => 'sync']);
        $room = $this->privateRoom();
        $this->send('alice', $room)->assertCreated();
        \Illuminate\Support\Facades\Bus::assertDispatched(DeliverChatPush::class,
            fn ($job) => $job->connection === 'database');
        \Illuminate\Support\Facades\Bus::assertNotDispatchedAfterResponse(DeliverChatPush::class);
    }

    public function test_global_reply_reaction_push_and_spoiler_preview(): void
    {
        $this->join('alice');
        $this->join('bob');
        $id = $this->send('alice', extra: ['spoiler' => true])->json('data.id');
        $this->send('bob', extra: ['reply_to_id' => $id])->assertCreated()->assertJsonPath('data.reply.body', null)->assertJsonPath('data.reply.display_name', 'Alice');
        $this->assertCount(1, $this->store->get('push_outbox'));
        $path = "/api/v2/chat/rooms/global/messages/$id/reactions";
        $this->asUser('bob')->postJson($path, ['emoji' => '❤️', 'active' => true])->assertOk()->assertJsonPath('data.reactions.0.count', 1);
        $this->postJson($path, ['emoji' => '❤️', 'active' => true])->assertOk();
        $this->assertCount(2, $this->store->get('push_outbox'));
        $this->postJson($path, ['emoji' => '❤️', 'active' => false])->assertOk()->assertJsonPath('data.reactions', []);
        $this->assertCount(2, $this->store->get('push_outbox'));
        $this->send('alice', extra: ['reply_to_id' => $id])->assertCreated();
        $this->assertCount(2, $this->store->get('push_outbox'));
        $this->send('bob', extra: ['reply_to_id' => '1'])->assertNotFound();
    }

    private function privateRoom(): string
    {
        $this->join('alice');
        $room = $this->asUser('alice')->postJson('/api/v2/chat/invite-rooms', ['type' => 'global', 'room_name' => 'Friends', 'invitee_ids' => ['bob']])->assertOk()->json('data.room_id');
        $invite = $this->asUser('bob')->getJson('/api/v2/chat/invites')->assertOk()->json('data.invites.0.invite_id');
        $this->postJson("/api/v2/chat/invites/$invite/respond", ['accept' => true])->assertOk();
        $this->store->update(['push_outbox' => null]);

        return $room;
    }

    public function test_private_invitation_access_reply_push_dedup_and_room_expiry(): void
    {
        $room = $this->privateRoom();
        $this->asUser('eve')->postJson("/api/v2/chat/invite-rooms/$room/join")->assertForbidden();
        $id = $this->send('alice', $room)->assertCreated()->json('data.id');
        $this->assertCount(1, $this->store->get('push_outbox'));
        $this->send('bob', $room, ['reply_to_id' => $id])->assertCreated();
        $this->assertCount(2, $this->store->get('push_outbox'));
        $this->travel(61)->minutes();
        DB::table('session_tokens')->update(['access_expires_at' => now()->addHour()]);
        $this->send('bob', $room)->assertGone();
        $this->asUser('bob')->getJson('/api/v2/chat/invite-rooms')->assertJsonPath('data.rooms', []);
    }

    public function test_room_creator_controls_moderation_while_members_can_read_chat(): void
    {
        $room = $this->privateRoom();
        $id = $this->send('alice', $room)->json('data.id');
        $this->assertNotNull($this->store->get("rooms/$room/messages/$id"));
        $this->assertNull($this->store->get("user_messages/bob/$room/$id"));
        $this->asUser('bob')->getJson("/api/v2/chat/rooms/$room/messages")->assertJsonCount(1, 'data.messages');
        $this->asUser('bob')->postJson("/api/v2/chat/rooms/$room/blocks", ['user_id' => 'alice', 'blocked' => true])->assertForbidden();
    }

    public function test_invitation_links_are_account_bound_and_decline_does_not_grant_access(): void
    {
        $this->join('alice');
        $room = $this->asUser('alice')->postJson('/api/v2/chat/invite-rooms', ['type' => 'global', 'room_name' => 'Friends', 'invitee_ids' => ['bob']])->json('data.room_id');
        $invite = reset($this->store->data['invites']);
        $token = $invite['invitation_token'];
        $this->asUser('eve')->getJson("/api/v2/chat/invitation-links/$token")->assertForbidden();
        $this->asUser('bob')->postJson("/api/v2/chat/invitation-links/$token/respond", ['accept' => false])->assertOk()->assertJsonPath('data.accepted', false);
        $this->postJson("/api/v2/chat/invite-rooms/$room/join")->assertForbidden();
        $this->getJson("/api/v2/chat/invitation-links/$token")->assertGone();
    }

    public function test_pin_report_and_firebase_session_lease_are_authorized(): void
    {
        $this->join('alice');
        $this->join('bob');
        $id = $this->send('alice')->json('data.id');
        $this->asUser('bob')->postJson("/api/v2/chat/rooms/global/messages/$id/pin")->assertForbidden();
        DB::table('admin_users')->insert(['admin_uid' => 'alice']);
        $this->asUser('alice')->postJson("/api/v2/chat/rooms/global/messages/$id/pin")->assertOk()->assertJsonPath('data.pinned', true);
        $this->getJson('/api/v2/chat/rooms/global/pins')->assertJsonCount(1, 'data.pins');
        $this->postJson("/api/v2/chat/rooms/global/messages/$id/report", ['reason' => 'Spam'])->assertOk();
        $tokenResponse = $this->postJson('/api/v2/chat/firebase/token')->assertOk()
            ->assertJsonPath('data.is_admin', true);
        $token = $tokenResponse->json('data.custom_token');
        $this->assertSame('alice', json_decode($token, true)['uid']);
        $this->postJson('/api/v2/chat/firebase/lease', ['active_room_id' => 'unknown'])->assertOk()->assertJsonPath('data.room_projection_refreshed', false);
        $this->postJson('/api/v2/chat/firebase/lease', ['active_room_id' => 'global'])->assertOk();
        $expiry = reset($this->store->data['access']['alice'])['expires_at'];
        $this->assertLessThanOrEqual(now()->addSeconds(90)->valueOf(), $expiry);
    }

    public function test_push_delivery_does_not_replay_a_claim(): void
    {
        $room = $this->privateRoom();
        $this->send('alice', $room);
        $id = (string) array_key_first($this->store->get('push_outbox'));
        $mock = $this->mock(FCMNotificationController::class);
        $mock->shouldReceive('sendToToken')->once()->withArgs(fn ($token, $title, $body, $image, $key, $data) => $token === 'fcm-bob' && $key === 'chat_message')->andReturn(['success' => true]);
        $job = new DeliverChatPush($id);
        $job->handle(app(ChatService::class), $mock);
        $job->handle(app(ChatService::class), $mock);
        $this->assertSame('sent', $this->store->get("push_outbox/$id/status"));
    }

    public function test_push_delivery_suppresses_only_a_live_visible_transcript_in_the_same_room(): void
    {
        $room = $this->privateRoom();
        $push = $this->mock(FCMNotificationController::class);
        $push->shouldReceive('sendToToken')->times(4)->andReturn(['success' => true]);
        foreach ([
            ['same' => true, 'chat_visible' => true, 'live' => true, 'status' => 'cancelled'],
            ['same' => true, 'chat_visible' => false, 'live' => true, 'status' => 'sent'],
            ['same' => true, 'chat_visible' => true, 'live' => false, 'status' => 'sent'],
            ['same' => false, 'chat_visible' => true, 'live' => true, 'status' => 'sent'],
            ['same' => true, 'chat_visible' => false, 'live' => false, 'status' => 'sent'],
        ] as $case) {
            $this->store->update(['push_outbox' => null, 'room_presence' => null]);
            $presenceRoom = $case['same'] ? $room : 'global';
            $this->store->update(["room_presence/$presenceRoom/bob/session" => [
                'chat_visible' => $case['chat_visible'], 'expires_at' => now()->addSeconds($case['live'] ? 90 : -1)->valueOf(),
            ]]);
            $this->send('alice', $room)->assertCreated();
            $id = (string) array_key_first($this->store->get('push_outbox'));
            (new DeliverChatPush($id))->handle(app(ChatService::class), $push);
            $this->assertSame($case['status'], $this->store->get("push_outbox/$id/status"));
        }
    }

    public function test_hidden_heartbeat_cannot_be_overwritten_by_a_late_visible_heartbeat(): void
    {
        $room = $this->privateRoom();
        $path = "/api/v2/chat/rooms/$room/heartbeat";
        $this->asUser('bob')->postJson($path, ['visible' => true, 'chat_visible' => true, 'visibility_id' => 'tab', 'visibility_sequence' => 10])->assertOk();
        $this->postJson($path, ['visible' => false, 'chat_visible' => true, 'visibility_id' => 'tab', 'visibility_sequence' => 20])->assertOk();
        $this->postJson($path, ['visible' => true, 'chat_visible' => true, 'visibility_id' => 'tab', 'visibility_sequence' => 15])->assertOk();
        $presence = array_values($this->store->get("room_presence/$room/bob"))[0];
        $this->assertFalse($presence['chat_visible']);
        $this->assertSame(0, $presence['expires_at']);
        $this->send('alice', $room)->assertCreated();
        $id = (string) array_key_first($this->store->get('push_outbox'));
        $push = $this->mock(FCMNotificationController::class);
        $push->shouldReceive('sendToToken')->once()->andReturn(['success' => true]);
        (new DeliverChatPush($id))->handle(app(ChatService::class), $push);
        $this->assertSame('sent', $this->store->get("push_outbox/$id/status"));
    }

    public function test_push_delivery_skips_messages_read_or_deleted_while_queued(): void
    {
        $room = $this->privateRoom();
        $push = $this->mock(FCMNotificationController::class);
        $push->shouldNotReceive('sendToToken');
        foreach (['read', 'deleted'] as $reason) {
            $this->store->update(['push_outbox' => null]);
            $message = $this->send('alice', $room)->assertCreated()->json('data.id');
            if ($reason === 'read') {
                $this->asUser('bob')->postJson("/api/v2/chat/rooms/$room/read", ['message_id' => $message])->assertOk();
            } else {
                $this->store->update(["rooms/$room/messages/$message/deleted" => true]);
            }
            $id = (string) array_key_first($this->store->get('push_outbox'));
            (new DeliverChatPush($id))->handle(app(ChatService::class), $push);
            $this->assertSame('cancelled', $this->store->get("push_outbox/$id/status"));
        }
    }

    public function test_visible_room_does_not_suppress_pending_invitations(): void
    {
        $this->asUser('alice')->postJson('/api/v2/chat/invite-rooms', ['type' => 'global', 'room_name' => 'Friends', 'invitee_ids' => ['bob']])->assertOk();
        $id = (string) array_key_first($this->store->get('push_outbox'));
        $item = $this->store->get("push_outbox/$id");
        $this->store->update(["room_presence/{$item['room_id']}/bob/session" => ['chat_visible' => true, 'expires_at' => now()->addMinute()->valueOf()]]);
        $push = $this->mock(FCMNotificationController::class);
        $push->shouldReceive('sendToToken')->once()->andReturn(['success' => true]);
        (new DeliverChatPush($id))->handle(app(ChatService::class), $push);
        $this->assertSame('sent', $this->store->get("push_outbox/$id/status"));
    }

    public function test_movie_chat_accepts_public_ids_and_preserves_numeric_room_history(): void
    {
        DB::table('movie')->insert(['num' => 12, 'id' => 'Ab9cDe1234', 'title' => 'Movie', 'isEnable' => true]);
        $join = '/api/v2/chat/rooms/join';
        $this->asUser('alice')->postJson($join, ['type' => 'movie', 'content_id' => '12'])
            ->assertOk()->assertJsonPath('data.room_id', 'movie-12')->assertJsonPath('data.content_id', 'Ab9cDe1234');
        // Existing rooms stored the numeric catalog key before this fix.
        $this->store->update(['rooms/movie-12/state/content_id' => '12', 'rooms/movie-12/state/content_num' => null]);
        $message = $this->send('alice', 'movie-12')->assertCreated()->json('data.id');
        $this->postJson($join, ['type' => 'movie', 'content_id' => 'Ab9cDe1234'])
            ->assertOk()->assertJsonPath('data.room_id', 'movie-12')->assertJsonPath('data.content_id', 'Ab9cDe1234');
        $this->getJson('/api/v2/chat/rooms/movie-12/messages')->assertOk()->assertJsonPath('data.messages.0.id', $message);
        $this->asUser('bob')->postJson($join, ['type' => 'movie', 'content_id' => 'Ab9cDe1234'])->assertOk();
        $this->getJson('/api/v2/chat/unread?type=movie&content_id=Ab9cDe1234')->assertOk()->assertJsonPath('data.rooms.0.key', 'movie:Ab9cDe1234')
            ->assertJsonPath('data.rooms.0.unread_count', 1);
        $this->send('bob', 'movie-12', ['moment' => ['seconds' => 10, 'content_type' => 'movie', 'content_id' => 'Ab9cDe1234']])->assertCreated();
        $this->send('bob', 'movie-12', ['moment' => ['seconds' => 10, 'content_type' => 'movie', 'content_id' => '12']])->assertCreated();
        $this->send('bob', 'movie-12', ['moment' => ['seconds' => 10, 'content_type' => 'movie', 'content_id' => 'another-movie']])->assertUnprocessable();
        $this->store->update(['rooms/movie-12/members/bob/active' => false]);
        $this->postJson($join, ['type' => 'movie', 'content_id' => 'Ab9cDe1234'])->assertForbidden();
    }

    public function test_episode_chat_uses_the_current_episode_catalog(): void
    {
        $id = '00000000-0000-4000-8000-000000000001';
        DB::table('episodes')->insert(['num' => 7, 'id' => $id, 'title' => 'Episode One']);
        $this->asUser('alice')->postJson('/api/v2/chat/rooms/join', ['type' => 'episode', 'content_id' => $id])
            ->assertOk()->assertJsonPath('data.room_id', 'episode-7')->assertJsonPath('data.content_title', 'Episode One');
        $this->asUser('bob')->postJson('/api/v2/chat/rooms/join', ['type' => 'episode', 'content_id' => '7'])
            ->assertOk()->assertJsonPath('data.room_id', 'episode-7');
        $this->send('bob', 'episode-7', ['moment' => ['seconds' => 10, 'content_type' => 'episode', 'content_id' => $id]])->assertCreated();
    }

    public function test_main_badge_excludes_title_chats_and_player_badges_include_only_the_current_title(): void
    {
        $private = $this->privateRoom();
        DB::table('movie')->insert([
            ['num' => 1, 'id' => 'film-one', 'title' => 'One', 'isEnable' => true],
            ['num' => 2, 'id' => 'film-two', 'title' => 'Two', 'isEnable' => true],
        ]);
        DB::table('episodes')->insert(['num' => 1, 'id' => 'episode-one', 'title' => 'Episode One']);
        foreach (['alice', 'bob'] as $uid) {
            $this->join($uid);
            foreach ([['movie', 'film-one'], ['movie', 'film-two'], ['episode', 'episode-one']] as [$type, $content]) {
                $this->asUser($uid)->postJson('/api/v2/chat/rooms/join', ['type' => $type, 'content_id' => $content])->assertOk();
            }
        }
        // A watch room belongs to the matching player, unlike ordinary private chat.
        $this->store->update(['rooms/901/state' => ['active' => true, 'can_send' => true, 'room_type' => 'invite',
            'content_type' => 'movie', 'content_id' => 'film-one', 'room_name' => 'Watch One'],
            'rooms/901/members' => $this->store->get("rooms/$private/members"), 'user_rooms/bob/901' => true]);
        foreach (['global', $private, 'movie-1', 'movie-2', 'episode-1', '901'] as $room) {
            $this->send('alice', $room)->assertCreated();
        }
        $main = $this->asUser('bob')->getJson('/api/v2/chat/unread')->assertOk()->assertJsonPath('data.total_unread', 2);
        $this->assertEqualsCanonicalizing(['global', 'invite:'.$private], array_column($main->json('data.rooms'), 'key'));
        foreach (['film-one', '1'] as $id) {
            $player = $this->getJson('/api/v2/chat/unread?type=movie&content_id='.$id)->assertOk()->assertJsonPath('data.total_unread', 4);
            $this->assertEqualsCanonicalizing(['global', 'invite:'.$private, 'movie:film-one', 'invite:901'], array_column($player->json('data.rooms'), 'key'));
        }
        $episode = $this->getJson('/api/v2/chat/unread?type=episode&content_id=episode-one')->assertOk()->assertJsonPath('data.total_unread', 3);
        $this->assertEqualsCanonicalizing(['global', 'invite:'.$private, 'episode:episode-one'], array_column($episode->json('data.rooms'), 'key'));
        $this->assertNull($this->store->get('reads/bob/movie-1'), 'Filtering badges never acknowledges movie chat reads.');
    }

    public function test_content_chat_rejects_invalid_missing_and_unavailable_titles(): void
    {
        $join = '/api/v2/chat/rooms/join';
        $this->asUser('alice')->postJson($join, ['type' => 'movie'])->assertUnprocessable();
        $this->postJson($join, ['type' => 'movie', 'content_id' => 'bad/path'])->assertUnprocessable();
        $this->postJson($join, ['type' => 'movie', 'content_id' => 'missing-movie'])->assertNotFound();
        DB::table('movie')->insert(['num' => 1, 'id' => 'hidden', 'title' => 'Hidden', 'isEnable' => false]);
        $this->postJson($join, ['type' => 'movie', 'content_id' => 'hidden'])->assertNotFound();
        DB::table('movie')->where('num', 1)->update(['isEnable' => true, 'status' => 'Draft']);
        $this->postJson($join, ['type' => 'movie', 'content_id' => 'hidden'])->assertNotFound();
        DB::table('episodes')->insert(['num' => 1, 'id' => 'hidden-episode', 'title' => 'Hidden', 'is_active' => false]);
        $this->postJson($join, ['type' => 'episode', 'content_id' => 'hidden-episode'])->assertNotFound();
        DB::table('episodes')->where('num', 1)->update(['is_active' => true, 'status' => 'Draft']);
        $this->postJson($join, ['type' => 'episode', 'content_id' => 'hidden-episode'])->assertNotFound();
        $this->assertNull($this->store->get('rooms'));
    }

    public function test_movie_suggestions_are_resolved_on_server_and_moments_match_the_room(): void
    {
        DB::table('movie')->insert(['num' => 1, 'id' => 'movie-one', 'title' => 'Family Movie', 'poster' => 'https://example.test/poster.jpg', 'isEnable' => true, 'isChildMode' => true]);
        DB::table('movie')->insert(['num' => 2, 'id' => 'movie-two', 'title' => 'Adult Movie', 'isEnable' => true, 'isAgeRestricted' => true]);
        $this->join('alice');
        $this->asUser('alice')->getJson('/api/v2/chat/rooms/global/movie-suggestions?q=Movie&isChildMode=1')->assertOk()->assertJsonCount(1, 'data.movies');
        $this->send('alice', extra: ['movie_suggestion' => ['id' => 'movie-one', 'title' => 'Forged']])->assertCreated()->assertJsonPath('data.movie_suggestion.title', 'Family Movie');
        $this->send('alice', extra: ['movie_suggestion' => ['id' => 'movie-two'], 'isChildMode' => true])->assertUnprocessable();
        $this->postJson('/api/v2/chat/rooms/join', ['type' => 'movie', 'content_id' => '1'])->assertOk();
        $this->send('alice', 'movie-1', ['moment' => ['seconds' => 12, 'content_type' => 'movie', 'content_id' => '1']])->assertCreated()->assertJsonPath('data.moment.seconds', 12);
        $this->send('alice', 'movie-1', ['moment' => ['seconds' => 12, 'content_type' => 'movie', 'content_id' => '2']])->assertUnprocessable();
    }

    public function test_contact_lookup_accepts_national_or_explicit_country_numbers_without_guessing(): void
    {
        $this->asUser('alice')->postJson('/api/v2/chat/invitees/lookup', ['phone' => '9876543211'])->assertOk()->assertJsonPath('data.user_id', 'bob');
        $this->postJson('/api/v2/chat/invitees/lookup', ['phone' => '+91 98765 43211'])->assertOk()->assertJsonPath('data.user_id', 'bob');
        $this->postJson('/api/v2/chat/invitees/lookup', ['phone' => '+1 9876543211'])->assertNotFound();
    }

    public function test_creator_can_end_room_and_shared_card_does_not_admit_without_accepting(): void
    {
        $room = $this->privateRoom();
        $id = $this->send('alice', extra: ['room_invite' => ['room_id' => $room]])->assertCreated()->json('data.id');
        $this->join('eve');
        $this->asUser('eve')->postJson("/api/v2/chat/rooms/global/messages/$id/invitation")->assertOk()->assertJsonPath('data.accepted', false);
        $this->postJson("/api/v2/chat/invite-rooms/$room/join")->assertForbidden();
        $this->asUser('bob')->postJson("/api/v2/chat/invite-rooms/$room/end")->assertForbidden();
        $this->asUser('alice')->postJson("/api/v2/chat/invite-rooms/$room/end")->assertOk();
        $this->asUser('bob')->getJson("/api/v2/chat/rooms/$room/messages")->assertGone();
    }

    public function test_legacy_clients_keep_http_and_scheduled_expiry_does_not_touch_watch_rooms(): void
    {
        $room = $this->privateRoom();
        $this->asUser('alice')->withHeader('X-Chat-Protocol', 'legacy')->postJson('/api/v2/chat/rooms/join', ['type' => 'global'])->assertJsonPath('data.firebase_realtime', false);
        $this->store->update(['private_expiries/watch' => now()->subHour()->valueOf(), 'rooms/watch/state' => ['active' => true, 'room_type' => 'invite', 'content_type' => 'movie', 'expires_at' => now()->subHour()->valueOf()]]);
        $this->travel(61)->minutes();
        $this->artisan('chat:maintain')->assertSuccessful();
        $this->assertFalse($this->store->get("rooms/$room/state/active"));
        $this->assertTrue($this->store->get('rooms/watch/state/active'));
    }

    public function test_upgraded_history_opens_at_latest_page_while_legacy_keeps_unread_anchor(): void
    {
        $this->join('alice');
        $updates = [];
        for ($id = 100; $id < 175; $id++) {
            $updates["rooms/global/messages/$id"] = ['id' => (string) $id, 'room_id' => 'global',
                'sender_id' => 'alice', 'sender_name' => 'Alice', 'client_op_id' => 'r'.$id,
                'body' => 'Message '.$id, 'spoiler' => false, 'deleted' => false,
                'created_at_iso' => now()->toIso8601String(), 'cursor' => $id];
            $updates['room_message_index/global/'.FirebaseChatStore::key($id)] = ['sender_id' => 'alice', 'deleted' => false];
        }
        $updates['rooms/global/last_message_id'] = '174';
        $this->store->update($updates);
        $this->join('bob');
        $this->assertNull($this->store->get('user_messages/bob/global'));
        $this->asUser('bob')->withHeader('X-Chat-Protocol', 'legacy')->getJson('/api/v2/chat/rooms/global/messages?initial=1')->assertOk()
            ->assertJsonCount(30, 'data.messages')->assertJsonPath('data.messages.0.id', '100')
            ->assertJsonPath('data.messages.29.id', '129')->assertJsonPath('data.initial_after', '99')
            ->assertJsonPath('data.has_more', true);
        $first = $this->asUser('bob')->withHeader('X-Chat-Protocol', 'rtdb-2')->getJson('/api/v2/chat/rooms/global/messages?initial=1')->assertOk()
            ->assertJsonCount(30, 'data.messages')->assertJsonPath('data.messages.0.id', '145')
            ->assertJsonPath('data.messages.29.id', '174')->assertJsonPath('data.initial_after', null)
            ->assertJsonPath('data.has_more', true);
        $this->assertNull($this->store->get('reads/bob/global'), 'Loading/caching must never acknowledge a message.');
        $this->getJson('/api/v2/chat/rooms/global/messages?after=129')->assertOk()->assertJsonCount(30, 'data.messages')
            ->assertJsonPath('data.messages.0.id', '130')->assertJsonPath('data.messages.29.id', '159')->assertJsonPath('data.has_more', true);
        $this->getJson('/api/v2/chat/rooms/global/messages?after=129&limit=10')->assertOk()->assertJsonCount(10, 'data.messages')
            ->assertJsonPath('data.messages.0.id', '130')->assertJsonPath('data.messages.9.id', '139')->assertJsonPath('data.has_more', true);
        $this->getJson('/api/v2/chat/rooms/global/messages?after=129&limit=31')->assertUnprocessable();
        $this->getJson('/api/v2/chat/rooms/global/messages?after=129&limit=0')->assertUnprocessable();
        $this->getJson('/api/v2/chat/rooms/global/messages?after=159')->assertOk()->assertJsonCount(15, 'data.messages')->assertJsonPath('data.has_more', false);
        $this->postJson('/api/v2/chat/rooms/global/read', ['message_id' => '109'])->assertOk()->assertJsonPath('data.badge.unread_count', 65);
        $this->withHeader('X-Chat-Protocol', 'rtdb-2')->getJson('/api/v2/chat/rooms/global/messages?initial=1')->assertOk()
            ->assertJsonPath('data.messages.0.id', '145')->assertJsonPath('data.messages.29.id', '174');
        $this->postJson('/api/v2/chat/rooms/global/read', ['message_id' => '174'])->assertOk();
        $this->withHeader('X-Chat-Protocol', 'rtdb-2')->getJson('/api/v2/chat/rooms/global/messages?initial=1')->assertOk()
            ->assertJsonPath('data.first_unread_id', null)->assertJsonPath('data.initial_after', null)->assertJsonPath('data.messages.0.id', '145');
    }
}
