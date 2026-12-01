<?php

namespace App\Services\Chat;

use Illuminate\Support\Facades\Cache;

/** Server-only metadata; unread calculations never need message bodies. */
class ChatMessageIndex
{
    public function __construct(private FirebaseChatStore $store) {}

    public static function entry(array $message): array
    {
        return ['sender_id' => $message['sender_id'], 'deleted' => (bool) ($message['deleted'] ?? false)];
    }

    public function ensure(string $room): void
    {
        $key = 'chat:message-index:v1:'.hash('sha256', $room);
        if (Cache::get($key)) {
            return;
        }
        Cache::lock($key.':lock', 120)->block(10, function () use ($room, $key) {
            if (! $this->store->get("room_message_index_ready/$room")) {
                // Existing rooms are upgraded once, in bounded batches. New
                // sends write the index atomically with the canonical message.
                $progress = $this->store->get("room_message_index_progress/$room");
                $latest = $progress === null ? $this->store->query("rooms/$room/messages", 'cursor', null, null, 1) : [];
                $through = $progress['through'] ?? ($latest ? max(array_column($latest, 'cursor')) : 0);
                $after = (int) ($progress['after'] ?? 0);
                while ($after < $through) {
                    $page = $this->store->query("rooms/$room/messages", 'cursor', $after + 1, $through, 100, true);
                    if (! $page) {
                        break;
                    }
                    $updates = [];
                    foreach ($page as $message) {
                        $cursor = (int) $message['cursor'];
                        $updates["room_message_index/$room/".FirebaseChatStore::key($cursor)] = self::entry($message);
                        $after = max($after, $cursor);
                    }
                    if ($updates) {
                        // A timed-out request resumes at its last committed
                        // batch instead of downloading old history again.
                        $updates["room_message_index_progress/$room"] = compact('after', 'through');
                        $this->store->update($updates);
                    }
                }
                $this->store->update(["room_message_index_ready/$room" => true, "room_message_index_progress/$room" => null]);
            }
            Cache::put($key, true, 300);
        });
    }

    /** @return array{count: int, first: ?string} */
    public function unread(string $room, string $uid, int $read, int $revision): array
    {
        $this->ensure($room);
        $key = 'chat:unread-index:v1:'.hash('sha256', json_encode([$room, $uid, $read, $revision]));
        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        // Include both read position and room revision: new messages/read
        // acknowledgements take effect immediately, even during the cache TTL.
        return Cache::lock($key.':lock', 30)->block(10, fn () => Cache::remember($key, 15, function () use ($room, $uid, $read) {
            $count = 0;
            $first = null;
            foreach ($this->pages($room, $read) as $page) {
                foreach ($page as $cursor => $entry) {
                    if ($entry['sender_id'] !== $uid && ! $entry['deleted']) {
                        $first ??= (string) (int) $cursor;
                        $count++;
                    }
                }
            }

            return compact('count', 'first');
        }));
    }

    public function firstUnread(string $room, string $uid, int $read): ?string
    {
        $this->ensure($room);
        foreach ($this->pages($room, $read) as $page) {
            foreach ($page as $cursor => $entry) {
                if ($entry['sender_id'] !== $uid && ! $entry['deleted']) {
                    return (string) (int) $cursor;
                }
            }
        }

        return null;
    }

    private function pages(string $room, int $after): \Generator
    {
        do {
            $page = $this->store->query("room_message_index/$room", '$key', $after + 1, null, 100, true);
            ksort($page);
            yield $page;
            if ($page) {
                $after = (int) array_key_last($page);
            }
        } while (count($page) === 100);
    }
}
