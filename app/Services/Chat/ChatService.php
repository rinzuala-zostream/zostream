<?php

namespace App\Services\Chat;

use App\Support\AdminAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChatService
{
    public function __construct(public FirebaseChatStore $store) {}

    private function publish(array $updates, ?callable $markStage = null): void
    {
        $this->store->update($updates);
        if ($markStage !== null) {
            $markStage('firebase_update_ms');
        }
        foreach (array_keys($updates) as $path) {
            if (str_starts_with($path, 'push_outbox/')) {
                try {
                    // Queue the job; afterResponse executes it synchronously at
                    // termination and can keep API workers occupied by FCM I/O.
                    \App\Jobs\DeliverChatPush::dispatch(substr($path, strlen('push_outbox/')));
                } catch (\Throwable $e) {
                    // The write already committed. Maintenance retries the durable
                    // pending outbox when the queue becomes available again.
                    report($e);
                }
            }
        }
        if ($markStage !== null) {
            $markStage('push_queue_submission_ms');
        }
    }

    public function locked(string $room, callable $work): mixed
    {
        // Use a shared database/Redis cache store on every API/queue host.
        $ttl = max(1, (int) config('services.chat.room_lock_ttl_seconds', 120));
        $wait = max(1, (int) config('services.chat.room_lock_wait_seconds', 10));

        return Cache::lock('chat:room:'.hash('sha256', $room), $ttl)->block($wait, $work);
    }

    /** Promote restricted publication records into the existing durable push outbox.
     * This is intentionally a trusted-server step; restricted Firebase identities
     * never receive permission to write push_outbox directly.
     */
    public function promotePublicationOutbox(int $limit = 100, ?string $roomId = null, ?string $onlyMessageId = null): int
    {
        $promoted = 0;
        if ($limit <= 0) return 0;
        // Completed intents remain for audit. Never download that growing
        // history on every maintenance tick; enumerate rooms shallowly and
        // fetch only indexed pending records within the remaining batch size.
        foreach ($roomId === null ? $this->store->childKeys('publication_outbox') : [$roomId] as $room) {
            if ($promoted >= $limit) break;
            $records = $onlyMessageId === null
                ? $this->store->query("publication_outbox/$room", 'status', 'pending', 'pending', $limit - $promoted, true)
                : [$onlyMessageId => $this->store->get("publication_outbox/$room/$onlyMessageId")];
            foreach ($records as $messageId => $item) {
                if ($promoted >= $limit || ! is_array($item) || ($item['status'] ?? null) !== 'pending') continue;
                $state = $this->store->get("rooms/$room/state") ?? [];
                $message = $this->store->get("rooms/$room/messages/$messageId") ?? [];
                $recipients = [];
                if (($state['room_type'] ?? null) === 'invite') {
                    foreach ($this->store->get("rooms/$room/members") ?? [] as $uid => $member) {
                        if (($member['active'] ?? false) && (string) $uid !== (string) ($item['sender_id'] ?? '')) $recipients[] = (string) $uid;
                    }
                }
                $updates = ["publication_outbox/$room/$messageId/status" => 'queued'];
                foreach (array_unique($recipients) as $uid) {
                    $deliveryId = hash('sha256', "publication:$room:$messageId:$uid");
                    $updates["push_outbox/$deliveryId"] = [
                        'status' => 'pending', 'recipient' => $uid, 'sender' => $item['sender_id'] ?? '',
                        'room_id' => (string) $room, 'created_at' => now()->timestamp,
                        'body' => ($message['sender_name'] ?? 'Someone').': '.mb_substr((string) ($message['body'] ?? ''), 0, 160),
                        'kind' => 'message', 'data' => ['key' => 'chat_activity', 'room_id' => (string) $room,
                            'room_type' => $state['room_type'] ?? 'invite', 'notification_id' => $deliveryId,
                            'message_id' => (string) $messageId],
                    ];
                }
                $this->store->update($updates);
                foreach ($updates as $path => $_) if (str_starts_with($path, 'push_outbox/')) {
                    try { \App\Jobs\DeliverChatPush::dispatch(substr($path, strlen('push_outbox/'))); } catch (\Throwable $e) { report($e); }
                }
                $promoted++;
            }
        }

        return $promoted;
    }

    public function user(string $uid): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $uid), 403, 'Your chat identity is unavailable.');
        $user = DB::table('user')->where('uid', $uid)->first(['uid', 'username', 'name']);
        abort_unless($user, 403, 'Your chat identity is unavailable.');

        $username = trim((string) ($user->username ?? ''));
        $name = trim((string) ($user->name ?? ''));
        $displayName = $username !== '' ? $username : (
            preg_match('/^[\p{L}\s]+$/u', $name) === 1 && preg_match('/\p{L}/u', $name) === 1
                ? $name
                : 'Viewer'
        );

        return ['uid' => $uid, 'name' => $displayName, 'is_admin' => app(AdminAccess::class)->isAdmin($uid)];
    }

    public function room(string $id, ?string $uid = null, bool $send = false): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id), 404);
        $state = $this->authorizeRoomState($this->store->get("rooms/$id/state"));
        if ($uid !== null) {
            $this->authorizeMember($state, $this->store->get("rooms/$id/members/$uid"), $send);
        }

        return $state;
    }

    private function authorizeRoomState(mixed $state): array
    {
        abort_unless(is_array($state), 404, 'This chat room is unavailable.');
        // Watch rooms are deliberately excluded from ordinary chat expiry.
        $expired = ($state['room_type'] ?? '') === 'invite' && empty($state['content_type'])
            && empty($state['watch_active']) && (int) ($state['expires_at'] ?? PHP_INT_MAX) <= now()->valueOf();
        abort_unless(($state['active'] ?? false) && ! $expired, 410, 'This room has ended.');

        return $state;
    }

    private function authorizeMember(array $state, mixed $member, bool $send): void
    {
        abort_unless(($member['active'] ?? false) === true, 403, 'You are not a member of this room.');
        if ($send) {
            abort_unless(($member['can_send'] ?? false) && ($state['can_send'] ?? false), 403, 'You cannot send messages in this room.');
        }
    }

    public function descriptor(string $id, string $uid): array
    {
        $s = $this->room($id, $uid);

        return ['room_id' => $id, 'room_type' => $s['room_type'], 'room_name' => $s['room_name'] ?? null,
            'content_type' => $s['content_type'] ?? null, 'content_id' => $s['content_id'] ?? null,
            'content_title' => $s['content_title'] ?? null, 'is_host' => ($s['creator_id'] ?? '') === $uid,
            'is_admin' => $this->user($uid)['is_admin'], 'user_id' => $uid,
            'firebase_realtime' => true, 'sync_cursor' => (int) ($s['sync_cursor'] ?? 0),
            'change_event_cursor' => (int) ($s['change_event_cursor'] ?? 0),
            'history_pagination' => true, 'first_unread_id' => $this->firstUnread($id, $uid),
            'last_read_message_id' => (string) ($this->store->get("reads/$uid/$id") ?? '0'),
            'last_message_id' => (string) ($this->store->get("rooms/$id/last_message_id") ?? '0'),
            'shared_room_events' => $this->sharedRoomEventsEnabled(),
            'channel' => '', 'websocket_url' => '', 'watch_position_ms' => 0];
    }

    public function join(array $actor, string $type, ?string $content): array
    {
        $title = null;
        if ($type !== 'global') {
            abort_unless(preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $content ?? ''), 422, 'Choose a valid title.');
            $query = DB::table($type === 'movie' ? 'movie' : 'episodes');
            // Playback uses public catalog IDs. Retain numeric IDs for older
            // clients, but resolve both to one room so history stays together.
            $title = (clone $query)->where('id', $content)->first();
            if (! $title && ctype_digit($content)) {
                $title = (clone $query)->where('num', $content)->first();
            }
            abort_unless($title && ($type === 'movie' ? $title->isEnable : $title->is_active)
                && $title->status === 'Published', 404, 'This title is unavailable.');
        }
        $id = $type === 'global' ? 'global' : $type.'-'.$title->num;

        return $this->locked($id, function () use ($actor, $type, $title, $id) {
            $uid = $actor['uid'];
            $s = $this->store->get("rooms/$id/state");
            if (! $s) {
                $s = ['active' => true, 'can_send' => true, 'room_type' => $type, 'content_id' => $title ? (string) $title->id : null,
                    'content_num' => $title ? (string) $title->num : null,
                    'content_type' => $type === 'global' ? null : $type, 'content_title' => $title?->title,
                    'room_name' => $type === 'global' ? 'Global Chat' : $title->title, 'sync_cursor' => 0];
                $this->store->update(["rooms/$id/state" => $s]);
            }
            $this->room($id);
            if ($title && (($s['content_id'] ?? null) !== (string) $title->id || ! isset($s['content_num']))) {
                $this->store->update(["rooms/$id/state/content_id" => (string) $title->id,
                    "rooms/$id/state/content_num" => (string) $title->num]);
            }
            $newIndex = ! $this->store->get("user_rooms/$uid/$id");
            $this->store->update(["user_rooms/$uid/$id" => true]);
            $member = $this->store->get("rooms/$id/members/$uid");
            // A denied member is never silently reactivated by joining.
            abort_if(is_array($member) && ! ($member['active'] ?? false), 403, 'Your room access has been removed.');
            if (! $member) {
                $this->store->update(["rooms/$id/members/$uid" => $this->membership($actor), "user_rooms/$uid/$id" => true]);
            }
            if ($newIndex) {
                $updates = [];
                $this->accountEvent($updates, $uid, $this->store->nextCursor(), 'room_state_invalidated');
                $this->store->update($updates);
            }

            return $this->descriptor($id, $uid);
        });
    }

    private function membership(array $actor): array
    {
        return ['active' => true, 'can_send' => true, 'user_id' => $actor['uid'],
            'display_name' => $actor['name'], 'is_admin' => $actor['is_admin'], 'joined_at' => now()->toIso8601String()];
    }

    public function message(string $room, string $id): array
    {
        abort_unless(ctype_digit($id), 404);
        $record = $this->store->get("rooms/$room/messages/$id");
        abort_unless(is_array($record), 404, 'This message is unavailable.');

        return $record;
    }

    public function publicMessage(array $r, string $uid): array
    {
        $reactions = [];
        $mine = [];
        foreach ($r['reaction_users'] ?? [] as $emojiKey => $users) {
            $emoji = base64_decode(strtr($emojiKey, '-_', '+/'));
            $visible = array_filter($users, fn ($active) => $active);
            if ($visible) {
                $reactions[] = ['emoji' => $emoji, 'count' => count($visible)];
            }
            if ($users[$uid] ?? false) {
                $mine[] = $emoji;
            }
        }

        return ['id' => (string) $r['id'], 'room_id' => $r['room_id'], 'user_id' => $r['sender_id'],
            'request_id' => $r['client_op_id'], 'display_name' => $r['sender_name'], 'is_admin' => $r['sender_is_admin'] ?? false,
            'body' => $r['body'], 'spoiler' => $r['spoiler'], 'deleted' => $r['deleted'] ?? false,
            'created_at' => $r['created_at_iso'], 'reply_to_id' => $r['reply_to_id'] ?? null,
            'reply' => $r['reply'] ?? null, 'movie_suggestion' => $r['suggestion'] ?? null,
            'room_invite' => $r['invitation'] ?? null, 'moment' => $r['moment'] ?? null,
            'watch_invite' => $r['watch_invite'] ?? null, 'reactions' => $reactions, 'my_reactions' => $mine];
    }

    private function members(string $room): array
    {
        return array_filter($this->store->get("rooms/$room/members") ?? [], fn ($m) => ($m['active'] ?? false) === true);
    }

    private function accountEvent(array &$updates, string $uid, int $cursor, string $kind = 'unread_invalidated'): void
    {
        $updates['user_account_events/'.$uid.'/'.FirebaseChatStore::key($cursor)] = ['kind' => $kind, 'cursor' => $cursor];
    }

    private function sharedOnlyRoom(array $state): bool
    {
        return $this->sharedRoomEventsEnabled()
            && (bool) config('services.chat.shared_room_events_only', false)
            && (bool) config('services.chat.shared_room_events_compatibility_verified', false)
            && ($state['room_type'] ?? null) === 'global';
    }

    private function sharedRoomEventsEnabled(): bool
    {
        return (bool) config('services.chat.shared_room_events_enabled', false)
            && (bool) config('services.chat.shared_room_events_publication_safe', false);
    }

    private function event(array &$updates, string $room, array $record, int $cursor, string $kind,
        ?array $members = null, ?array $roomState = null, bool $legacyFanout = true): void
    {
        if (in_array($kind, ['created', 'deleted'], true)) {
            $updates["room_message_index/$room/".FirebaseChatStore::key($record['cursor'])] = ChatMessageIndex::entry($record);
        }

        if ($this->sharedRoomEventsEnabled()) {
            $roomState ??= $this->store->get("rooms/$room/state") ?? [];
            $sequence = (int) ($roomState['change_event_cursor'] ?? 0) + 1;
            $updates["rooms/$room/state/change_event_cursor"] = $sequence;
            $updates["rooms/$room/state/sync_cursor"] = $cursor;
            $updates["rooms/$room/change_events/".FirebaseChatStore::key($cursor)] = [
                'cursor' => $cursor,
                'sequence' => $sequence,
                'message_id' => (string) $record['id'],
                'revision' => $cursor,
                'kind' => $kind,
            ];
        }

        if (! $legacyFanout && ($roomState['room_type'] ?? null) === 'global') {
            $updates["rooms/$room/state/shared_only_through_cursor"] = $cursor;
        }

        if ($legacyFanout) {
            foreach ($members ?? $this->members($room) as $uid => $member) {
                $uid = (string) $uid;
                $updates['user_sync_events/'.$uid.'/'.$room.'/'.FirebaseChatStore::key($cursor)] = [
                    'kind' => $kind, 'message_id' => $record['id'], 'cursor' => $cursor, 'overlay_live' => $kind === 'created'];
                $this->accountEvent($updates, $uid, $cursor);
            }
        }
    }

    /**
     * Append a compact room-local unread event. The caller holds the room
     * mutation lock and publishes this cursor with the canonical mutation in
     * one RTDB multi-location update, so failed writes do not consume a cursor.
     */
    private function unreadEvent(array &$updates, string $room, array $state, string $kind, array $message): int
    {
        $cursor = (int) ($state['unread_event_cursor'] ?? 0) + 1;
        $updates["rooms/$room/state/unread_event_cursor"] = $cursor;
        $updates["rooms/$room/unread_events/".FirebaseChatStore::key($cursor)] = [
            'cursor' => $cursor,
            'message_id' => (string) $message['id'],
            'sender_id' => (string) $message['sender_id'],
            'kind' => $kind,
            'deleted' => $kind === 'deleted',
        ];

        return $cursor;
    }

    private function unreadState(string $room, string $uid, int $eventCursor, array $badge, ?int $readAt = null): array
    {
        $path = "unread_state/$uid/$room";
        $old = $this->store->get($path) ?? [];
        $readCursor = (int) ($badge['last_read_message_id'] ?? 0);

        return [
            'room_id' => $room,
            'event_cursor' => $eventCursor,
            'read_cursor' => $readCursor,
            'read_at' => $readAt ?? (int) ($this->store->get("read_timestamps/$uid/$room") ?? 0),
            'unread_count' => (int) ($badge['unread_count'] ?? 0),
            'first_unread_id' => $badge['first_unread_id'] ?? null,
            'last_message_id' => (string) ($badge['last_message_id'] ?? '0'),
            'revision' => (int) ($old['revision'] ?? 0) + 1,
        ];
    }

    private function push(array &$updates, string $recipient, string $sender, string $room, int $cursor, string $kind, string $body, array $roomState, array $extra = []): void
    {
        if ($recipient === $sender) {
            return;
        }
        $id = hash('sha256', "$cursor:$recipient");
        $updates["push_outbox/$id"] = ['status' => 'pending', 'recipient' => $recipient, 'sender' => $sender,
            'room_id' => $room, 'created_at' => now()->timestamp, 'body' => $body, 'kind' => $kind,
            'data' => array_merge(['key' => $kind === 'invite' ? 'chat_invite' : ($roomState['room_type'] === 'invite' ? 'chat_message' : 'chat_activity'),
                'room_id' => $room, 'room_type' => $roomState['room_type'], 'watch_content_id' => $roomState['content_id'] ?? '',
                'notification_id' => $id], $extra)];
    }

    public function send(array $actor, string $room, array $p, ?int $sessionId = null): array
    {
        if ((bool) config('services.chat.restricted_publication_enabled', false)) {
            abort_unless($sessionId !== null, 401, 'Authenticated session required.');
            $session = \App\Models\SessionTokenModel::find($sessionId);
            abort_unless($session, 401, 'Authenticated session required.');
            return app(ChatAtomicPublicationService::class)->publish($actor, $room, $p, $session);
        }
        $startedAt = microtime(true);
        $workStartedAt = null;
        $stageStartedAt = null;
        $stageDurations = [];
        $markStage = function (string $stage) use (&$stageStartedAt, &$stageDurations): void {
            $now = microtime(true);
            $stageDurations[$stage] = (int) round(($now - ($stageStartedAt ?? $now)) * 1000);
            $stageStartedAt = $now;
        };
        $work = function () use ($actor, $room, $p, &$workStartedAt, &$stageStartedAt, $markStage) {
            $workStartedAt = $stageStartedAt = microtime(true);
            $uid = $actor['uid'];
            abort_unless(preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $room), 404);
            $request = strtolower($p['request_id']);
            $snapshot = $this->store->getMany([
                'state' => "rooms/$room/state",
                'member' => "rooms/$room/members/$uid",
                'request' => "room_requests/$room/$uid/$request",
            ]);
            $markStage('send_preflight_reads_ms');
            $s = $this->authorizeRoomState($snapshot['state']);
            $this->authorizeMember($s, $snapshot['member'], true);
            $markStage('room_authorization_ms');
            abort_unless(! isset($p['room_id']) || $p['room_id'] === $room, 422, 'The selected chat room does not match this request.');
            if ($id = $snapshot['request']) {
                $message = $this->publicMessage($this->message($room, $id), $uid);
                $markStage('idempotent_retry_ms');

                return $message;
            }
            $markStage('dedupe_lookup_ms');
            $body = trim($p['body']);
            if ($body === '') {
                throw ValidationException::withMessages(['body' => 'Enter a message.']);
            }
            $reply = null;
            if ($replyID = $p['reply_to_id'] ?? null) {
                $original = $this->message($room, $replyID);
                abort_if(($original['deleted'] ?? false), 422, 'This reply target is unavailable.');
                $reply = ['id' => $original['id'], 'user_id' => $original['sender_id'], 'display_name' => $original['sender_name'],
                    'is_admin' => $original['sender_is_admin'] ?? false, 'body' => $original['spoiler'] ? null : $original['body'], 'spoiler' => $original['spoiler'], 'deleted' => false];
            }
            $suggestion = isset($p['movie_suggestion']) ? $this->movie($p['movie_suggestion']['id'], (bool) ($p['isChildMode'] ?? false), (bool) ($p['age_restriction'] ?? false)) : null;
            $invitation = null;
            if (isset($p['room_invite'])) {
                abort_unless(in_array($s['room_type'], ['global', 'movie', 'episode']), 422);
                $target = $this->room($p['room_invite']['room_id'], $uid);
                abort_unless(($target['creator_id'] ?? '') === $uid && empty($target['content_type']), 403);
                $invitation = ['room_id' => $p['room_invite']['room_id'], 'room_name' => $target['room_name'], 'active' => true];
            }
            if (isset($p['moment'])) {
                abort_unless(in_array($p['moment']['content_id'], array_filter([$s['content_id'] ?? null, $s['content_num'] ?? null]), true)
                    && ($s['content_type'] ?? null) === $p['moment']['content_type'], 422, 'This movie moment belongs to another title.');
            }
            $markStage('validation_and_extra_reads_ms');
            $cursor = $this->store->nextCursor();
            $markStage('cursor_transaction_ms');
            $id = (string) $cursor;
            $r = ['id' => $id, 'room_id' => $room, 'sender_id' => $uid, 'sender_name' => $actor['name'],
                'sender_is_admin' => $actor['is_admin'], 'client_op_id' => $request, 'body' => $body,
                'spoiler' => (bool) ($p['spoiler'] ?? false), 'deleted' => false, 'reply_to_id' => $replyID,
                'reply' => $reply, 'suggestion' => $suggestion, 'invitation' => $invitation, 'moment' => $p['moment'] ?? null,
                'created_at_iso' => now()->utc()->toIso8601String(), 'cursor' => $cursor];
            $u = ["rooms/$room/messages/$id" => $r, "room_requests/$room/$uid/$request" => $id,
                "rooms/$room/last_message_id" => $id, "rooms/$room/state/sync_cursor" => $cursor];
            if (config('services.chat.realtime_unread_enabled', false)) {
                $this->unreadEvent($u, $room, $s, 'created', $r);
            }
            if ($s['room_type'] === 'invite' && empty($s['content_type'])) {
                $u["rooms/$room/state/expires_at"] = now()->addHour()->valueOf();
                $u["private_expiries/$room"] = now()->addHour()->valueOf();
            }
            $sharedOnly = $this->sharedOnlyRoom($s);
            // Ordinary global sends do not need recipients unless legacy
            // projections remain enabled. Private-room notifications still
            // require the active member set.
            $members = ($sharedOnly && $s['room_type'] === 'global') ? [] : $this->members($room);
            $this->event($u, $room, $r, $cursor, 'created', $members, $s, ! $sharedOnly);
            $recipients = $s['room_type'] === 'invite' ? array_keys($members) : [];
            if ($reply) {
                $recipients[] = $reply['user_id'];
            }
            foreach (array_unique($recipients) as $recipient) {
                $this->push($u, (string) $recipient, $uid, $room, $cursor, $reply && $recipient === $reply['user_id'] ? 'reply' : 'message',
                    $actor['name'].($r['spoiler'] ? ': Spoiler message' : ': '.mb_substr($body, 0, 160)), $s, ['message_id' => $id]);
            }
            $markStage('projection_build_ms');
            $response = $this->publicMessage($r, $uid);
            $this->publish($u, $markStage);

            return $response;
        };

        // Use the same room lock as block, removal and closure operations. The
        // authorization read inside this lock is the single authoritative
        // recheck, and the lock orders cursor allocation with publication.
        $response = $this->locked($room, $work);

        $totalMs = (int) round((microtime(true) - $startedAt) * 1000);
        if ($totalMs >= 1000) {
            $workMs = $workStartedAt === null ? 0 : (int) round((microtime(true) - $workStartedAt) * 1000);
            \Illuminate\Support\Facades\Log::warning('Slow chat message send', [
                'room_id' => $room,
                'total_ms' => $totalMs,
                'lock_wait_ms' => max(0, $totalMs - $workMs),
                'stages' => $stageDurations,
            ]);
        }

        return $response;
    }

    public function history(string $room, string $uid, ?int $before, ?int $after, bool $initial = false, int $limit = 30, bool $latestInitial = false): array
    {
        $state = $this->room($room, $uid);
        $limit = max(1, min(30, $limit));
        $firstUnread = $initial ? $this->firstUnread($room, $uid) : null;
        $initialAfter = null;
        if ($initial && ! $latestInitial && $before === null && $after === null && $firstUnread !== null) {
            $after = max(0, (int) $firstUnread - 1);
            $initialAfter = (string) $after;
        }
        // Read canonical history so a newly admitted member can see older messages.
        $values = [];
        $cursor = $after;
        $end = $before;
        do {
            // Cache raw pages across viewers, but always authorize above and
            // render personal reactions below. Every message mutation advances
            // sync_cursor, so sends, deletes and reactions use a fresh cache key.
            $key = 'chat:history-page:v1:'.hash('sha256', json_encode([
                $room, (int) ($state['sync_cursor'] ?? 0), $cursor, $end, $limit, $after !== null,
            ]));
            $page = Cache::remember($key, 15, fn () => $this->store->query(
                "rooms/$room/messages", 'cursor', $cursor !== null ? $cursor + 1 : null,
                $end !== null ? $end - 1 : null, $limit + 1, $after !== null));
            if (! $page) {
                break;
            }
            uasort($page, fn ($a, $b) => $a['cursor'] <=> $b['cursor']);
            foreach ($page as $r) {
                if (! ($r['deleted'] ?? false)) {
                    $values[$r['id']] = $r;
                }
            }
            if ($after !== null) {
                $cursor = (int) end($page)['cursor'];
            } else {
                $end = (int) reset($page)['cursor'];
            }
        } while (count($values) <= $limit && count($page) === $limit + 1);
        uasort($values, fn ($a, $b) => $a['cursor'] <=> $b['cursor']);
        $more = count($values) > $limit;
        $values = array_slice(array_values($values), $after !== null ? 0 : -$limit, $limit);

        return ['messages' => array_map(fn ($r) => $this->publicMessage($r, $uid), $values), 'has_more' => $more,
            'first_unread_id' => $firstUnread, 'initial_after' => $initialAfter,
            'last_message_id' => (string) ($this->store->get("rooms/$room/last_message_id") ?? '0')];
    }

    private function firstUnread(string $room, string $uid): ?string
    {
        $after = (int) ($this->store->get("reads/$uid/$room") ?? 0);

        return (new ChatMessageIndex($this->store))->firstUnread($room, $uid, $after);
    }

    public function sync(string $room, string $uid, int $cursor, bool $sharedProtocol = false, array $knownMessageIds = []): array
    {
        $state = $this->room($room, $uid);
        if (! $sharedProtocol && $cursor < (int) ($state['shared_only_through_cursor'] ?? 0)) {
            abort(409, 'This client must be upgraded to recover shared room changes.');
        }
        $shared = $sharedProtocol && (int) ($state['change_event_cursor'] ?? 0) > 0;
        $items = [];
        if ($shared) {
            // Merge durable shared history with user projections so an upgraded
            // client can recover across a shared-only-to-legacy rollback.
            foreach (["rooms/$room/change_events", "user_sync_events/$uid/$room"] as $path) {
                foreach ($this->store->query($path, '$key', $cursor + 1, null, 101, true) as $key => $item) {
                    $items[$key] = isset($items[$key]) && ! isset($item['sequence']) ? $items[$key] : $item;
                }
            }
            ksort($items, SORT_STRING);
            $more = count($items) > 100;
            $items = array_slice($items, 0, 101, true);
        } else {
            $items = $this->store->query("user_sync_events/$uid/$room", '$key', $cursor + 1, null, 101, true);
            $more = count($items) > 100;
        }
        ksort($items);
        $events = [];
        $knownMessageIds = array_fill_keys(array_map('strval', $knownMessageIds), true);
        foreach (array_slice($items, 0, 100) as $item) {
            $cursor = max($cursor, $item['cursor']);
            if (in_array($item['kind'], ['created', 'deleted'])
                && ! ($sharedProtocol && $item['kind'] === 'created' && isset($knownMessageIds[(string) $item['message_id']]))) {
                $record = $this->store->get("rooms/$room/messages/".$item['message_id']);
                if (! $record) {
                    continue;
                }
                $item['message'] = $this->publicMessage($record, $uid);
            }
            $events[] = $item;
        }

        return ['cursor_expired' => false, 'next_cursor' => $cursor, 'has_more' => $more, 'events' => $events];
    }

    public function badge(string $room, string $uid, int $snapshot = 0, ?array $state = null): array
    {
        $s = $state ?? $this->room($room, $uid);
        $read = (int) ($this->store->get("reads/$uid/$room") ?? 0);
        $unread = (new ChatMessageIndex($this->store))->unread($room, $uid, $read, (int) ($s['sync_cursor'] ?? 0));

        return ['room_id' => $room, 'key' => $s['room_type'] === 'global' ? 'global' : ($s['room_type'] === 'invite' ? 'invite:'.$room : $s['room_type'].':'.$s['content_id']),
            'kind' => 'read', 'snapshot_cursor' => (string) $snapshot, 'read_through' => (string) $read,
            'unread_count' => $unread['count'], 'last_read_message_id' => (string) $read,
            'last_message_id' => (string) ($this->store->get("rooms/$room/last_message_id") ?? '0'),
            'first_unread_id' => $unread['first'],
            'unread_event_cursor' => (string) ($s['unread_event_cursor'] ?? 0),
            'read_at' => (string) ($this->store->get("read_timestamps/$uid/$room") ?? 0)];
    }

    public function unread(string $uid, string $type = 'global', ?string $content = null, bool $rtdb2 = false): array
    {
        $realtime = $rtdb2 && (bool) config('services.chat.realtime_unread_enabled', false);
        // A launcher counts only rooms reachable from its tabs. In particular,
        // title chats and Watch Together rooms never inflate the main launcher.
        $contentKeys = $content === null ? [] : [$content];
        if (in_array($type, ['movie', 'episode'], true) && $content !== null) {
            $query = DB::table($type === 'movie' ? 'movie' : 'episodes');
            $title = (clone $query)->where('id', $content)->first(['id', 'num']);
            if (! $title && ctype_digit($content)) {
                $title = (clone $query)->where('num', $content)->first(['id', 'num']);
            }
            if ($title) {
                $contentKeys = [(string) $title->id, (string) $title->num];
            }
        }
        // Capture the account cursor before reading room snapshots. Events that
        // arrive during the reads must still invalidate this summary on attach.
        $events = $this->store->query("user_account_events/$uid", '$key', null, null, 1);
        $snapshot = $events ? (int) array_key_last($events) : 0;
        $rooms = [];
        foreach (array_keys($this->store->get("user_rooms/$uid") ?? []) as $id) {
            try {
                $s = $this->room((string) $id, $uid);
                $ordinary = $s['room_type'] === 'global' || ($s['room_type'] === 'invite' && empty($s['content_type']));
                $matchingTitle = in_array($type, ['movie', 'episode'], true) && ($s['content_type'] ?? null) === $type
                    && in_array((string) ($s['content_id'] ?? ''), $contentKeys, true);
                if ($ordinary || $matchingTitle) {
                    if ($realtime) {
                        $rooms[] = $this->locked((string) $id, function () use ($id, $uid, $snapshot) {
                            // Sends, deletes, and reads use this same room lock.
                            // Capture read cursor, event watermark, and count in
                            // one snapshot before listeners attach.
                            $state = $this->room((string) $id, $uid);
                            $badge = $this->badge((string) $id, $uid, $snapshot, $state);
                            $eventCursor = (int) ($state['unread_event_cursor'] ?? 0);
                            $readAt = (int) ($this->store->get("read_timestamps/$uid/$id") ?? 0);
                            $unreadState = $this->unreadState((string) $id, $uid, $eventCursor, $badge, $readAt);
                            $this->store->update(["unread_state/$uid/$id" => $unreadState]);

                            return array_merge($badge, [
                                'event_cursor' => (string) $eventCursor,
                                'read_cursor' => (string) $unreadState['read_cursor'],
                                'read_at' => (string) $readAt,
                                'read_revision' => (string) $unreadState['revision'],
                                'metadata_path' => "chat_v1/rooms/$id/unread_events",
                                'read_state_path' => "chat_v1/unread_state/$uid/$id",
                            ]);
                        });
                    } else {
                        $rooms[] = $this->badge((string) $id, $uid, $snapshot, $s);
                    }
                }
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                if (! in_array($e->getStatusCode(), [403, 404, 410])) {
                    throw $e;
                }
            }
        }

        $result = ['rooms' => $rooms, 'total_unread' => array_sum(array_column($rooms, 'unread_count')), 'user_id' => $uid, 'is_admin' => $this->user($uid)['is_admin'],
            'channels' => [], 'websocket_url' => '', 'firebase_realtime' => $realtime, 'event_cursor' => (string) $snapshot,
            'unread_protocol' => $realtime ? 1 : 0];
        if ($realtime) {
            $result['user_rooms_path'] = "chat_v1/user_rooms/$uid";
            $result['account_room_ids'] = array_map('strval', array_keys($this->store->get("user_rooms/$uid") ?? []));
        }

        return $result;
    }

    public function read(string $room, string $uid, string $id): array
    {
        return $this->locked($room, function () use ($room, $uid, $id) {
            $this->room($room, $uid);
            $this->message($room, $id);
            $read = max((int) $id, (int) $this->store->get("reads/$uid/$room"));
            $u = ["reads/$uid/$room" => $read];
            $readAt = (int) ($this->store->get("read_timestamps/$uid/$room") ?? 0);
            if ($read > (int) ($this->store->get("reads/$uid/$room") ?? 0)) {
                $readAt = now()->valueOf();
                $u["read_timestamps/$uid/$room"] = $readAt;
            }
            $cursor = $this->store->nextCursor();
            $this->accountEvent($u, $uid, $cursor);
            $this->store->update($u);
            $state = $this->room($room, $uid);
            $badge = $this->badge($room, $uid, $cursor, $state);
            $eventCursor = (int) ($state['unread_event_cursor'] ?? 0);
            $unreadState = $this->unreadState($room, $uid, $eventCursor, $badge, $readAt);
            $this->store->update(["unread_state/$uid/$room" => $unreadState]);
            $badge['event_cursor'] = (string) $eventCursor;
            $badge['read_at'] = (string) $readAt;
            $badge['read_revision'] = (string) $unreadState['revision'];

            return ['room_id' => $room, 'last_read_message_id' => (string) $read, 'badge' => $badge];
        });
    }

    public function react(array $actor, string $room, string $id, string $emoji, bool $active): array
    {
        return $this->locked($room, function () use ($actor, $room, $id, $emoji, $active) {
            $uid = $actor['uid'];
            $roomState = $this->room($room, $uid, true);
            $r = $this->message($room, $id);
            abort_if($r['deleted'], 422);
            $key = rtrim(strtr(base64_encode($emoji), '+/', '-_'), '=');
            if ((bool) ($r['reaction_users'][$key][$uid] ?? false) === $active) {
                return $this->publicMessage($r, $uid);
            }
            if ($active) {
                $r['reaction_users'][$key][$uid] = true;
            } else {
                unset($r['reaction_users'][$key][$uid]);
            }
            $cursor = $this->store->nextCursor();
            $u = ["rooms/$room/messages/$id" => $r, "rooms/$room/state/sync_cursor" => $cursor];
            $sharedOnly = $this->sharedOnlyRoom($roomState);
            $this->event($u, $room, $r, $cursor, 'reactions', $sharedOnly ? [] : null, $roomState, ! $sharedOnly);
            if ($active) {
                $this->push($u, $r['sender_id'], $uid, $room, $cursor, 'reaction', $actor['name']." reacted $emoji to your message.", $roomState, ['message_id' => $id]);
            }
            $this->publish($u);

            return $this->publicMessage($r, $uid);
        });
    }

    public function pins(string $room, string $uid): array
    {
        $this->room($room, $uid);
        $pins = [];
        foreach ($this->store->get("rooms/$room/pins") ?? [] as $id => $active) {
            $r = $this->message($room, (string) $id);
            if (! $r['deleted']) {
                $pins[] = $this->publicMessage($r, $uid);
            }
        }

        return ['pins' => $pins, 'is_admin' => $this->user($uid)['is_admin']];
    }

    public function pin(array $actor, string $room, string $id, bool $active): array
    {
        return $this->locked($room, function () use ($actor, $room, $id, $active) {
            $roomState = $this->room($room, $actor['uid'], true);
            abort_unless($actor['is_admin'], 403, 'Administrator access is required.');
            $r = $this->message($room, $id);
            abort_if($r['deleted'], 422);
            $cursor = $this->store->nextCursor();
            $u = ["rooms/$room/pins/$id" => $active ?: null];
            $sharedOnly = $this->sharedOnlyRoom($roomState);
            $this->event($u, $room, $r, $cursor, 'pins', $sharedOnly ? [] : null, $roomState, ! $sharedOnly);
            // Route pin mutations through the same durable outbox dispatcher as
            // reactions and messages. This preserves the room lock, event
            // cursor and notification retry semantics for restricted state.
            $this->publish($u);

            return ['pinned' => $active];
        });
    }

    public function movie(string $id, bool $kids = false, bool $ageRestriction = false): array
    {
        $q = DB::table('movie')->where('isEnable', true)->where('status', 'Published')->where(fn ($q) => $q->where('id', $id)->orWhere('num', $id));
        if ($kids) {
            $q->where('isChildMode', true);
        }
        if (! $ageRestriction) {
            $q->where('isAgeRestricted', false);
        }
        $r = $q->first(['id', 'title', 'poster']);
        abort_unless($r, 422, 'This movie is unavailable.');

        return ['id' => (string) $r->id, 'title' => $r->title, 'poster' => $r->poster];
    }

    public function createRoom(array $actor, array $p): array
    {
        $room = (string) $this->store->nextCursor();

        return $this->locked($room, function () use ($actor, $p, $room) {
            $uid = $actor['uid'];
            $state = ['active' => true, 'can_send' => true, 'room_type' => 'invite',
                'room_name' => trim($p['room_name']), 'creator_id' => $uid,
                'created_at' => now()->valueOf(), 'expires_at' => now()->addHour()->valueOf(), 'sync_cursor' => 0];
            abort_if($state['room_name'] === '', 422, 'Enter a room name.');
            $u = ["rooms/$room/state" => $state, "rooms/$room/members/$uid" => $this->membership($actor), "user_rooms/$uid/$room" => true, "private_expiries/$room" => $state['expires_at']];
            $this->accountEvent($u, $uid, $this->store->nextCursor(), 'room_state_invalidated');
            // Validate invitees before creating any room.
            foreach ($p['invitee_ids'] as $other) {
                $this->user($other);
            }
            $this->store->update($u);
            $this->invitePeople($actor, $room, $p['invitee_ids'], false);

            return $this->descriptor($room, $uid);
        });
    }

    public function invitePeople(array $actor, string $room, array $ids, bool $lock = true): array
    {
        $work = function () use ($actor, $room, $ids) {
            $uid = $actor['uid'];
            $s = $this->room($room, $uid);
            abort_unless(($s['creator_id'] ?? '') === $uid && empty($s['content_type']), 403, 'Only the room creator can invite people.');
            $count = 0;
            $u = [];
            foreach (array_unique($ids) as $other) {
                $this->user($other);
                if ($other === $uid || ($this->store->get("rooms/$room/members/$other/active") ?? false)) {
                    continue;
                }
                $existing = $this->store->get("room_invitees/$room/$other");
                if ($existing && ($this->store->get("invites/$existing/status") ?? '') === 'pending') {
                    continue;
                }
                $id = (string) $this->store->nextCursor();
                $token = bin2hex(random_bytes(32));
                $invite = ['invite_id' => $id, 'room_id' => $room, 'room_name' => $s['room_name'],
                    'recipient' => $other, 'inviter_id' => $uid, 'inviter_name' => $actor['name'], 'status' => 'pending',
                    'invitation_token' => $token, 'created_at' => now()->valueOf(), 'watch_position_ms' => 0];
                $u["invites/$id"] = $invite;
                $u["invitation_links/$token"] = $id;
                $u["user_invites/$other/$id"] = true;
                $u["room_invitees/$room/$other"] = $id;
                $this->accountEvent($u, $other, (int) $id, 'room_state_invalidated');
                $this->push($u, $other, $uid, $room, (int) $id, 'invite', $actor['name'].' invited you to '.$s['room_name'], $s, ['invitation_token' => $token, 'invite_id' => $id]);
                $count++;
            }
            if ($u) {
                $this->publish($u);
            }

            return ['room_id' => $room, 'invite_count' => $count];
        };

        return $lock ? $this->locked($room, $work) : $work();
    }

    public function privateRooms(string $uid, ?string $recipient): array
    {
        $result = [];
        foreach (array_keys($this->store->get("user_rooms/$uid") ?? []) as $id) {
            try {
                $s = $this->room((string) $id, $uid);
                if ($s['room_type'] !== 'invite') {
                    continue;
                }
                $r = $this->descriptor((string) $id, $uid);
                if ($recipient) {
                    $r['recipient_joined'] = (bool) $this->store->get("rooms/$id/members/$recipient/active");
                }
                $result[] = $r;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                if (! in_array($e->getStatusCode(), [403, 404, 410])) {
                    throw $e;
                }
            }
        }

        return ['rooms' => $result];
    }

    public function invitations(string $uid): array
    {
        $result = [];
        foreach (array_keys($this->store->get("user_invites/$uid") ?? []) as $id) {
            $r = $this->store->get("invites/$id");
            if (! $r || $r['status'] !== 'pending') {
                continue;
            }
            try {
                $this->room($r['room_id']);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                if (in_array($e->getStatusCode(), [404, 410])) {
                    continue;
                } throw $e;
            }
            unset($r['recipient'], $r['inviter_id'], $r['invitation_token']);
            $result[] = $r;
        }

        return ['invites' => $result];
    }

    public function invitation(string $uid, string $id, ?bool $accept = null, bool $token = false): array
    {
        if ($token) {
            $id = (string) ($this->store->get("invitation_links/$id") ?? '');
        }
        abort_unless(ctype_digit($id), 404, 'This invitation is invalid.');
        $r = $this->store->get("invites/$id");
        abort_unless($r && $r['recipient'] === $uid, 403, 'Sign in with the invited Zo Stream account.');

        return $this->locked($r['room_id'], function () use ($uid, $id, $accept) {
            $r = $this->store->get("invites/$id");
            $room = $r['room_id'];
            $s = $this->room($room);
            abort_if($r['status'] === 'declined', 410, 'This invitation was declined.');
            if ($accept !== null && $r['status'] === 'pending') {
                $u = ["invites/$id/status" => $accept ? 'accepted' : 'declined'];
                if ($accept) {
                    $u["rooms/$room/members/$uid"] = $this->membership($this->user($uid));
                    $u["user_rooms/$uid/$room"] = true;
                }
                $cursor = $this->store->nextCursor();
                $this->accountEvent($u, $uid, $cursor, 'room_state_invalidated');
                $this->store->update($u);
                $r['status'] = $accept ? 'accepted' : 'declined';
            }

            return ['room_id' => $room, 'room_name' => $s['room_name'], 'content_type' => null, 'content_id' => null,
                'status' => $r['status'], 'accepted' => $r['status'] === 'accepted', 'inviter_name' => $r['inviter_name']];
        });
    }

    public function claimInvitation(array $actor, string $room, string $message): array
    {
        $uid = $actor['uid'];
        $this->room($room, $uid);
        $record = $this->message($room, $message);
        abort_if($record['deleted'], 404);
        $target = $record['invitation']['room_id'] ?? null;
        abort_unless($target, 404);

        return $this->locked($target, function () use ($uid, $target) {
            $s = $this->room($target);
            if ($this->store->get("rooms/$target/members/$uid/active")) {
                return ['room_id' => $target, 'accepted' => true];
            }
            $host = $this->user($s['creator_id']);
            $this->invitePeople($host, $target, [$uid], false);

            return ['room_id' => $target, 'accepted' => false];
        });
    }

    public function endRoom(array $actor, string $room): array
    {
        return $this->locked($room, function () use ($actor, $room) {
            $s = $this->room($room, $actor['uid']);
            abort_unless(($s['creator_id'] ?? '') === $actor['uid'] && empty($s['content_type']), 403);
            $u = ["rooms/$room/state/active" => false, "rooms/$room/state/can_send" => false];
            $cursor = $this->store->nextCursor();
            foreach ($this->members($room) as $uid => $m) {
                $this->accountEvent($u, (string) $uid, $cursor, 'room_state_invalidated');
            }
            $this->store->update($u);

            return ['ended' => true];
        });
    }

    /**
     * Remove or restore a room member. Blocking is scoped to one room; the
     * room's blocked UID projection is also consumed by the RTDB rules so the
     * blocked account cannot keep a live message subscription.
     */
    public function blockMember(array $actor, string $room, string $targetUid, bool $blocked): array
    {
        abort_if($targetUid === $actor['uid'], 422, 'You cannot block yourself from this room.');

        return $this->locked($room, function () use ($actor, $room, $targetUid, $blocked) {
            $state = $this->room($room);
            $isHost = ($state['room_type'] ?? '') === 'invite'
                && ($state['creator_id'] ?? '') === $actor['uid']
                && empty($state['content_type']);
            abort_unless(($actor['is_admin'] ?? false) || $isHost, 403, 'Only a room creator or administrator can manage blocked members.');

            $member = $this->store->get("rooms/$room/members/$targetUid");
            abort_unless(is_array($member), 404, 'This room member is unavailable.');
            abort_if(($state['creator_id'] ?? '') === $targetUid, 403, 'The room creator cannot be blocked.');
            $blockPath = "rooms/$room/blocked/$targetUid";
            $existing = $this->store->get($blockPath);
            if ($blocked && is_array($existing)) {
                return ['room_id' => $room, 'user_id' => $targetUid, 'blocked' => true];
            }
            if (! $blocked && ! is_array($existing)) {
                return ['room_id' => $room, 'user_id' => $targetUid, 'blocked' => false];
            }

            $updates = [];
            if ($blocked) {
                abort_unless(($member['active'] ?? false) === true, 409, 'This user is not an active room member.');
                $updates[$blockPath] = [
                    'user_id' => $targetUid,
                    'blocked_by' => $actor['uid'],
                    'created_at' => now()->utc()->toIso8601String(),
                    'previous_can_send' => (bool) ($member['can_send'] ?? false),
                ];
                $updates["rooms/$room/members/$targetUid/active"] = false;
                $updates["rooms/$room/members/$targetUid/can_send"] = false;
            } else {
                abort_unless(($existing['blocked_by'] ?? '') === $actor['uid'] || ($actor['is_admin'] ?? false), 403,
                    'Only the moderator who blocked this user or an administrator can unblock them.');
                $updates[$blockPath] = null;
                $updates["rooms/$room/members/$targetUid/active"] = true;
                $updates["rooms/$room/members/$targetUid/can_send"] = (bool) ($existing['previous_can_send'] ?? true);
            }

            $cursor = $this->store->nextCursor();
            $updates["rooms/$room/state/sync_cursor"] = $cursor;
            foreach ($this->members($room) as $uid => $_member) {
                $this->accountEvent($updates, (string) $uid, $cursor, 'room_state_invalidated');
            }
            $this->accountEvent($updates, $targetUid, $cursor, 'room_state_invalidated');
            $this->store->update($updates);

            return ['room_id' => $room, 'user_id' => $targetUid, 'blocked' => $blocked];
        });
    }
}
