<?php

namespace App\Services\Chat;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Uri;
use Kreait\Firebase\Contract\Database;
use Kreait\Firebase\Database\Transaction;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Http\HttpClientOptions;
use RuntimeException;

class FirebaseChatStore
{
    private ?Database $database = null;

    private ?Factory $firebaseFactory = null;

    private ?ClientInterface $readClient = null;

    private function factory(): Factory
    {
        $emulatorHost = trim((string) getenv('FIREBASE_DATABASE_EMULATOR_HOST'));
        if ($emulatorHost !== '') {
            $projectId = trim((string) getenv('GOOGLE_CLOUD_PROJECT'));
            $databaseHost = parse_url((string) config('firebase.database_url'), PHP_URL_HOST);

            // The emulator harness is deliberately pinned to a demo namespace.
            // Fail closed if inherited .env/config values point anywhere else.
            if (!in_array($emulatorHost, ['127.0.0.1:9000', '127.0.0.1:9005', '127.0.0.1:9006'], true)
                || $projectId !== 'demo-zostream'
                || $databaseHost !== 'demo-zostream-default-rtdb.firebaseio.com') {
                throw new RuntimeException('Unsafe Firebase Emulator configuration; refusing to initialize FirebaseChatStore.');
            }

            // firebase-php 8.6+ sends its emulator owner token directly and
            // does not load service-account credentials or exchange OAuth.
            return (new Factory)->withProjectId($projectId);
        }

        if ($this->firebaseFactory !== null) {
            return $this->firebaseFactory;
        }
        $factory = (new Factory)->withServiceAccount((string) config('firebase.credentials'));
        if (extension_loaded('curl')) {
            // Share connections between concurrent reads and SDK transactions/writes.
            $factory = $factory->withHttpClientOptions(HttpClientOptions::default()
                ->withGuzzleConfigOption('handler', new CurlMultiHandler));
        }

        return $this->firebaseFactory = $factory;
    }

    private function database(): Database
    {
        return $this->database ??= $this->factory()
            ->withDatabaseUri((string) config('firebase.database_url'))->createDatabase();
    }

    public function get(string $path): mixed
    {
        return $this->database()->getReference('chat_v1/'.$path)->getValue();
    }

    /** Enumerate immediate children without downloading their contents. */
    public function childKeys(string $path): array
    {
        $children = $this->database()->getReference('chat_v1/'.$path)->shallow()->getValue();

        return is_array($children) ? array_map('strval', array_keys($children)) : [];
    }

    /** Read independent leaves concurrently, without downloading their common parent. */
    public function getMany(array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        // Keep emulator validation and routing in the established SDK get path.
        if (trim((string) getenv('FIREBASE_DATABASE_EMULATOR_HOST')) !== '' || ! extension_loaded('curl')) {
            return array_map(fn (string $path) => $this->get($path), $paths);
        }

        $client = $this->parallelReadClient();
        $base = new Uri((string) config('firebase.database_url'));
        $requests = [];
        foreach ($paths as $key => $path) {
            $uri = $base->withPath('/chat_v1/'.trim($path, '/').'.json');
            $requests[$key] = $client->requestAsync('GET', $uri);
        }
        // A failed leaf fails the entire read; never authorize against partial data.
        $responses = Utils::unwrap($requests);
        $values = [];
        foreach ($responses as $key => $response) {
            $values[$key] = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        }

        return $values;
    }

    protected function parallelReadClient(): ClientInterface
    {
        // The same factory shares the SDK's credential/token cache with normal writes.
        return $this->readClient ??= $this->factory()->createApiClient();
    }

    public function update(array $values): void
    {
        $updates = [];
        foreach ($values as $path => $value) {
            $updates['chat_v1/'.$path] = $value;
        }
        $this->database()->getReference()->update($updates);
    }

    public function query(string $path, string $order = 'cursor', int|string|null $start = null, int|string|null $end = null, ?int $limit = null, bool $first = false): array
    {
        $query = $this->database()->getReference('chat_v1/'.$path);
        $query = match ($order) {
            '$key' => $query->orderByKey(), '$value' => $query->orderByValue(), default => $query->orderByChild($order)
        };
        if ($start !== null) {
            $query = $query->startAt($order === '$key' ? self::key($start) : $start);
        }
        if ($end !== null) {
            $query = $query->endAt($order === '$key' ? self::key($end) : $end);
        }
        if ($limit !== null) {
            $query = $first ? $query->limitToFirst($limit) : $query->limitToLast($limit);
        }

        return $query->getValue() ?: [];
    }

    public static function key(int|string $cursor): string
    {
        return str_pad((string) $cursor, 20, '0', STR_PAD_LEFT);
    }

    public function nextCursor(): int
    {
        $ref = $this->database()->getReference('chat_v1/last_cursor');

        $startedAt = microtime(true);
        $attempts = [];
        $committed = false;
        try {
            $cursor = retry(5, function () use ($ref, &$attempts) {
                $attempt = ['snapshot_ms' => 0, 'write_ms' => 0];
                $stageStartedAt = microtime(true);
                $phase = 'snapshot';
                try {
                    return $this->database()->runTransaction(function (Transaction $transaction) use ($ref, &$attempt, &$stageStartedAt, &$phase) {
                        $previous = (int) $transaction->snapshot($ref)->getValue();
                        $attempt['snapshot_ms'] = (int) round((microtime(true) - $stageStartedAt) * 1000);
                        $next = max(now()->valueOf() * 1000, $previous + 1);
                        $phase = 'write';
                        $stageStartedAt = microtime(true);
                        $transaction->set($ref, $next);
                        $attempt['write_ms'] = (int) round((microtime(true) - $stageStartedAt) * 1000);

                        return $next;
                    });
                } catch (\Throwable $e) {
                    $attempt[$phase.'_ms'] = (int) round((microtime(true) - $stageStartedAt) * 1000);
                    // Record types only: exception messages can contain remote request details.
                    $attempt['error_type'] = $e::class;
                    $attempt['cause_type'] = $e->getPrevious() ? $e->getPrevious()::class : null;
                    throw $e;
                } finally {
                    $attempts[] = $attempt;
                }
            }, 10, fn ($e) => $e instanceof \Kreait\Firebase\Exception\Database\TransactionFailed);
            $committed = true;

            return $cursor;
        } finally {
            $totalMs = (int) round((microtime(true) - $startedAt) * 1000);
            if ($totalMs >= 1000 || count($attempts) > 1) {
                \Illuminate\Support\Facades\Log::warning('Slow chat cursor allocation', [
                    'total_ms' => $totalMs,
                    'attempt_count' => count($attempts),
                    'committed' => $committed,
                    'attempts' => $attempts,
                ]);
            }
        }
    }

    public function customToken(string $uid, array $claims): string
    {
        return $this->factory()->createAuth()->createCustomToken($uid, $claims)->toString();
    }
}
