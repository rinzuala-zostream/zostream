<?php

namespace App\Services;

use App\Models\New\Plan;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

class AppleSubscriptionVerifier
{
    /** Fetch from Apple's authenticated TLS endpoint; never accept a client-decoded receipt. */
    public function verify(string $transactionId, Plan $plan, ?string $productId, ?string $userId = null): array
    {
        $config = config('services.apple_server');
        $expectedProduct = $config['products'][$plan->id] ?? null;
        abort_unless($expectedProduct && !empty($config['issuer_id']) && !empty($config['key_id'])
            && !empty($config['private_key']) && !empty($config['bundle_id']), 503, 'Apple verification is not configured.');
        $now = time();
        $jwt = JWT::encode(['iss' => $config['issuer_id'], 'iat' => $now, 'exp' => $now + 300,
            'aud' => 'appstoreconnect-v1', 'bid' => $config['bundle_id']],
            str_replace('\\n', "\n", $config['private_key']), 'ES256', $config['key_id']);
        $sandbox = ($config['environment'] ?? 'Production') === 'Sandbox';
        $host = $sandbox ? 'https://api.storekit-sandbox.apple.com' : 'https://api.storekit.apple.com';
        $response = Http::withToken($jwt)->acceptJson()->timeout(10)->get($host.'/inApps/v1/transactions/'.rawurlencode($transactionId));
        abort_unless($response->successful(), 422, 'Apple transaction could not be verified.');
        // Payload is obtained directly from Apple over TLS, not from request input.
        $parts = explode('.', (string) $response->json('signedTransactionInfo'));
        abort_unless(count($parts) === 3, 422, 'Invalid Apple transaction response.');
        $payload = json_decode(JWT::urlsafeB64Decode($parts[1]), true);
        abort_unless(is_array($payload) && (string) ($payload['transactionId'] ?? '') === $transactionId
            && ($payload['bundleId'] ?? null) === $config['bundle_id']
            && ($payload['environment'] ?? null) === ($sandbox ? 'Sandbox' : 'Production')
            && ($payload['productId'] ?? null) === $expectedProduct
            && (!$productId || $productId === $expectedProduct)
            && empty($payload['revocationDate'])
            && (($payload['type'] ?? '') !== 'Auto-Renewable Subscription'
                || (is_numeric($payload['expiresDate'] ?? null) && (int) $payload['expiresDate'] > time() * 1000))
            && in_array($payload['type'] ?? '', ['Auto-Renewable Subscription', 'Non-Renewing Subscription'], true)
            && (empty($payload['appAccountToken']) || strcasecmp($payload['appAccountToken'], (string) $userId) === 0),
            422, 'Apple transaction does not match this purchase.');
        return $payload;
    }
}
