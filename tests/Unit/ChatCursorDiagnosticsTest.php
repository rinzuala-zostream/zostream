<?php

namespace Tests\Unit;

use App\Services\Chat\FirebaseChatStore;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Database;
use Kreait\Firebase\Database\ApiClient;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Exception\Database\PreconditionFailed;
use Kreait\Firebase\Exception\Database\TransactionFailed;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use Tests\TestCase;

class ChatCursorDiagnosticsTest extends TestCase
{
    private function store(array $responses, array &$history): FirebaseChatStore
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $uri = new Uri('https://demo-chat.firebaseio.com');
        $database = new Database($uri, new ApiClient(
            new Client(['handler' => $handler]),
            UrlBuilder::create((string) $uri),
            new DatabaseApiExceptionConverter(new ErrorResponseParser),
        ));
        $store = new FirebaseChatStore;
        (new \ReflectionProperty(FirebaseChatStore::class, 'database'))->setValue($store, $database);

        return $store;
    }

    public function test_successful_cursor_stays_monotonic_without_retry_logging(): void
    {
        Log::spy();
        $history = [];
        $store = $this->store([
            new Response(200, ['ETag' => 'one'], '9000000000000000'),
            new Response(200, [], '9000000000000001'),
        ], $history);
        $this->assertSame(9000000000000001, $store->nextCursor());
        $this->assertCount(2, $history);
        $this->assertSame('one', $history[1]['request']->getHeaderLine('if-match'));
        Log::shouldNotHaveReceived('warning');
    }

    public function test_conflict_retry_is_reported_without_changing_allocation_semantics(): void
    {
        Log::spy();
        $history = [];
        $store = $this->store([
            new Response(200, ['ETag' => 'one'], '9000000000000000'),
            new Response(412, [], '{"error":"changed"}'),
            new Response(200, ['ETag' => 'two'], '9000000000000001'),
            new Response(200, [], '9000000000000002'),
        ], $history);
        $this->assertSame(9000000000000002, $store->nextCursor());
        $this->assertCount(4, $history);
        $this->assertSame('two', $history[3]['request']->getHeaderLine('if-match'));
        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $details) {
            $this->assertSame('Slow chat cursor allocation', $message);
            $this->assertSame(2, $details['attempt_count']);
            $this->assertTrue($details['committed']);
            $this->assertSame(PreconditionFailed::class, $details['attempts'][0]['cause_type']);
            $this->assertArrayHasKey('snapshot_ms', $details['attempts'][1]);
            $this->assertArrayHasKey('write_ms', $details['attempts'][1]);

            return true;
        });
    }

    public function test_exhausted_cursor_retries_remain_a_failure(): void
    {
        Log::spy();
        $history = [];
        $responses = [];
        for ($i = 0; $i < 5; $i++) {
            $responses[] = new Response(200, ['ETag' => 'one'], '9000000000000000');
            $responses[] = new Response(412, [], '{"error":"changed"}');
        }
        $store = $this->store($responses, $history);
        try {
            $store->nextCursor();
            $this->fail('Exhausted retries must not return an allocated cursor.');
        } catch (TransactionFailed) {
            $this->assertCount(10, $history);
        }
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $details) =>
            $message === 'Slow chat cursor allocation' && $details['attempt_count'] === 5 && ! $details['committed']);
    }
}
