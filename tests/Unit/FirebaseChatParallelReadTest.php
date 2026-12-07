<?php

namespace Tests\Unit;

use App\Services\Chat\FirebaseChatStore;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class FirebaseChatParallelReadTest extends TestCase
{
    private function store(ClientInterface $client): FirebaseChatStore
    {
        return new class($client) extends FirebaseChatStore
        {
            public function __construct(private ClientInterface $client) {}

            protected function parallelReadClient(): ClientInterface
            {
                return $this->client;
            }
        };
    }

    public function test_all_leaf_requests_are_started_before_any_result_is_awaited(): void
    {
        if (! extension_loaded('curl') || getenv('FIREBASE_DATABASE_EMULATOR_HOST')) {
            $this->markTestSkipped('Requires the production parallel transport path.');
        }
        config(['firebase.database_url' => 'https://demo-chat.firebaseio.com']);
        $requested = [];
        $bodies = ['{"active":true}', '{"active":true,"can_send":true}', 'null'];
        $client = new Client(['handler' => function (RequestInterface $request) use (&$requested, $bodies) {
            $index = count($requested);
            $requested[] = (string) $request->getUri();
            $promise = null;
            $promise = new Promise(function () use (&$promise, &$requested, $bodies, $index) {
                $this->assertCount(3, $requested, 'Waiting early would serialize these independent reads.');
                $promise->resolve(new Response(200, [], $bodies[$index]));
            });

            return $promise;
        }]);
        $result = $this->store($client)->getMany([
            'state' => 'rooms/global/state',
            'member' => 'rooms/global/members/alice',
            'request' => 'room_requests/global/alice/op',
        ]);
        $this->assertSame([
            'https://demo-chat.firebaseio.com/chat_v1/rooms/global/state.json',
            'https://demo-chat.firebaseio.com/chat_v1/rooms/global/members/alice.json',
            'https://demo-chat.firebaseio.com/chat_v1/room_requests/global/alice/op.json',
        ], $requested);
        $this->assertSame(['state' => ['active' => true], 'member' => ['active' => true, 'can_send' => true], 'request' => null], $result);
    }

    public function test_failed_leaf_never_returns_partial_authorization_data(): void
    {
        if (! extension_loaded('curl') || getenv('FIREBASE_DATABASE_EMULATOR_HOST')) {
            $this->markTestSkipped('Requires the production parallel transport path.');
        }
        config(['firebase.database_url' => 'https://demo-chat.firebaseio.com']);
        $handler = new \GuzzleHttp\Handler\MockHandler([
            new Response(200, [], '{"active":true}'),
            new Response(503, [], '{"error":"unavailable"}'),
        ]);
        $client = new Client(['handler' => \GuzzleHttp\HandlerStack::create($handler)]);
        $this->expectException(RequestException::class);
        $this->store($client)->getMany(['state' => 'rooms/global/state', 'member' => 'rooms/global/members/alice']);
    }
}
