<?php

namespace App\Services\Chat;

use Kreait\Firebase\Contract\Database;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Http\HttpClientOptions;
use RuntimeException;

/**
 * Constructs only scoped RTDB clients. It intentionally has no unrestricted
 * database accessor and never retries through FirebaseChatStore.
 */
final class ChatRestrictedFirebaseClientFactory
{
    public function client(array $capability, string $scope = 'publisher'): Database
    {
        $this->validate($capability, $scope);
        $uid = match ($scope) {
            'publisher' => (string) $capability['publisher'],
            'coordinator' => 'coord-'.(string) $capability['publisher'],
            'allocator' => 'id-'.(string) $capability['publisher'],
            default => throw new RuntimeException('Unsupported restricted scope'),
        };
        $factory = new Factory;
        $credentials = (string) config('firebase.credentials');
        $emulator = trim((string) getenv('FIREBASE_DATABASE_EMULATOR_HOST'));
        if ($emulator !== '') {
            if (!in_array($emulator, ['127.0.0.1:9014', '127.0.0.1:9000', '127.0.0.1:9005', '127.0.0.1:9006'], true)
                || (string) getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-zostream') {
                throw new RuntimeException('Unsafe Firebase Emulator configuration.');
            }
            $factory = $factory->withProjectId('demo-zostream');
        } elseif ($credentials !== '') {
            $factory = $factory->withServiceAccount($credentials)
                ->withProjectId((string) config('firebase.project_id', env('GOOGLE_CLOUD_PROJECT')));
        } else {
            throw new RuntimeException('Restricted Firebase credentials are not configured.');
        }
        return $factory->withDatabaseUri((string) config('firebase.database_url'))
            ->withDatabaseAuthVariableOverride(['uid' => $uid])
            ->withHttpClientOptions(HttpClientOptions::default()->withTimeout(15.0))
            ->createDatabase();
    }

    private function validate(array $capability, string $scope): void
    {
        foreach (['actor', 'room', 'session', 'operation', 'publisher', 'expires_at', 'revoked', 'proof'] as $field) {
            if (!array_key_exists($field, $capability)) throw new RuntimeException('Incomplete capability.');
        }
        $expectedScope = match ($scope) { 'publisher' => 'create', 'coordinator' => 'lease', 'allocator' => 'allocate', default => throw new RuntimeException('Unsupported restricted scope') };
        if (($capability['scope'] ?? null) !== $expectedScope || $capability['operation'] !== $expectedScope) throw new RuntimeException('Capability operation is not permitted.');
        if (!preg_match('/^cp-[a-f0-9]{40}$/D', (string) $capability['publisher'])
            || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', (string) $capability['room'])
            || !preg_match('/^[A-Za-z0-9:_-]{1,128}$/D', (string) $capability['actor'])
            || !preg_match('/^[a-f0-9]{64}$/D', (string) $capability['session'])) {
            throw new RuntimeException('Invalid capability identity.');
        }
        if ($capability['revoked'] === true || (int) $capability['expires_at'] <= now()->valueOf()) {
            throw new RuntimeException('Capability is expired or revoked.');
        }
        $payload = implode('|', [$capability['actor'], $capability['room'], $capability['session'], $capability['operation'], $capability['publisher'], $capability['expires_at']]);
        $expected = hash_hmac('sha256', $payload, (string) config('app.key'));
        if (!is_string($capability['proof']) || !hash_equals($expected, $capability['proof'])) {
            throw new RuntimeException('Capability proof is invalid.');
        }
    }
}
