<?php

namespace Tests\Unit;

use App\Services\Chat\ChatService;
use App\Services\Chat\FirebaseChatStore;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChatHistoryBandwidthTest extends TestCase
{
    public function test_pages_are_shared_but_personal_reactions_and_authorization_are_not(): void
    {
        Cache::flush();
        $store = new class extends FirebaseChatStore
        {
            public int $revision = 10;

            public int $queries = 0;

            public bool $allowed = true;

            public function get(string $path): mixed
            {
                if (str_ends_with($path, '/state')) {
                    return ['active' => true, 'sync_cursor' => $this->revision];
                }
                if (str_contains($path, '/members/')) {
                    return ['active' => $this->allowed];
                }

                return '10';
            }

            public function query(string $path, string $order = 'cursor', int|string|null $start = null, int|string|null $end = null, ?int $limit = null, bool $first = false): array
            {
                $this->queries++;

                return ['10' => [
                    'id' => '10', 'cursor' => 10, 'room_id' => 'global', 'sender_id' => 'alice',
                    'client_op_id' => 'op', 'sender_name' => 'Alice', 'body' => 'Hello',
                    'spoiler' => false, 'created_at_iso' => '2026-12-07T00:00:00Z',
                    'reaction_users' => [rtrim(strtr(base64_encode('❤️'), '+/', '-_'), '=') => ['alice' => true]],
                ]];
            }
        };
        $chat = new ChatService($store);
        $alice = $chat->history('global', 'alice', null, null);
        $bob = $chat->history('global', 'bob', null, null);
        $this->assertSame(1, $store->queries);
        $this->assertSame(['❤️'], $alice['messages'][0]['my_reactions']);
        $this->assertSame([], $bob['messages'][0]['my_reactions']);

        $store->revision++;
        $chat->history('global', 'alice', null, null);
        $this->assertSame(2, $store->queries, 'A room mutation must bypass the previous page.');
        $chat->history('global', 'alice', 11, null);
        $this->assertSame(3, $store->queries, 'Pagination bounds must have separate cache entries.');

        $store->allowed = false;
        $this->expectException(HttpException::class);
        $chat->history('global', 'bob', null, null);
    }
}
