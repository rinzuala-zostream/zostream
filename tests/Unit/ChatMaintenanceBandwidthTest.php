<?php

namespace Tests\Unit;

use App\Services\Chat\ChatService;
use App\Services\Chat\FirebaseChatStore;
use Tests\TestCase;

class ChatMaintenanceBandwidthTest extends TestCase
{
    public function test_no_idle_chat_maintenance_is_scheduled(): void
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        foreach (app(\Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
            $this->assertStringNotContainsString('chat:maintain', $event->command ?? '');
        }
    }

    public function test_a_send_notification_job_reads_only_its_committed_message_intent(): void
    {
        $store = new class extends FirebaseChatStore
        {
            public array $reads = [];

            public array $updates = [];

            public function childKeys(string $path): array
            {
                throw new \LogicException('Unexpected background scan');
            }

            public function query(string $path, string $order = 'cursor', int|string|null $start = null, int|string|null $end = null, ?int $limit = null, bool $first = false): array
            {
                throw new \LogicException('Unexpected background query');
            }

            public function get(string $path): mixed
            {
                $this->reads[] = $path;

                return match ($path) {
                    'publication_outbox/global/7' => ['status' => 'pending', 'sender_id' => 'alice'],
                    'rooms/global/state' => ['room_type' => 'global'],
                    'rooms/global/messages/7' => ['body' => 'Hello'],
                    default => throw new \LogicException($path),
                };
            }

            public function update(array $values): void
            {
                $this->updates[] = $values;
            }
        };
        (new \App\Jobs\PromoteChatPublication('global', '7'))->handle(new ChatService($store));
        $this->assertSame(['publication_outbox/global/7', 'rooms/global/state', 'rooms/global/messages/7'], $store->reads);
        $this->assertSame([['publication_outbox/global/7/status' => 'queued']], $store->updates);
    }

    public function test_maintenance_only_downloads_pending_intents_and_stops_at_batch_limit(): void
    {
        $store = new class extends FirebaseChatStore
        {
            public array $queries = [];

            public array $updates = [];

            public function childKeys(string $path): array
            {
                if ($path !== 'publication_outbox') {
                    throw new \LogicException($path);
                }

                return ['global', 'movie-1', 'movie-2'];
            }

            public function get(string $path): mixed
            {
                // A parent read would redownload every queued record.
                if ($path === 'publication_outbox') {
                    throw new \LogicException('Full outbox read');
                }
                if (str_ends_with($path, '/state')) {
                    return ['room_type' => 'global'];
                }

                return ['sender_name' => 'Alice', 'body' => 'Hello'];
            }

            public function query(string $path, string $order = 'cursor', int|string|null $start = null, int|string|null $end = null, ?int $limit = null, bool $first = false): array
            {
                $this->queries[] = [$path, $order, $start, $end, $limit, $first];

                return $path === 'publication_outbox/global' ? [] : ['1' => ['status' => 'pending', 'sender_id' => 'alice']];
            }

            public function update(array $values): void
            {
                $this->updates[] = $values;
            }
        };
        $chat = new ChatService($store);
        $this->assertSame(0, $chat->promotePublicationOutbox(0));
        $this->assertSame(1, $chat->promotePublicationOutbox(1));
        $this->assertSame([
            ['publication_outbox/global', 'status', 'pending', 'pending', 1, true],
            ['publication_outbox/movie-1', 'status', 'pending', 'pending', 1, true],
        ], $store->queries);
        $this->assertSame([['publication_outbox/movie-1/1/status' => 'queued']], $store->updates);
    }

    public function test_pending_intents_have_a_server_side_status_index(): void
    {
        $rules = json_decode(file_get_contents(base_path('Library/firebase/database.rules.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertContains('status', $rules['rules']['chat_v1']['publication_outbox']['$room']['.indexOn']);
    }
}
