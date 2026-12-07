<?php

namespace App\Services\Chat;

use App\Models\SessionTokenModel;
use App\Models\New\Devices;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Schema;

/**
 * Disabled-by-default issuer for short-lived, room-scoped RTDB publisher
 * identities. Deliberately not bound to a route or ChatService send flow.
 */
final class ChatPublicationCapabilityIssuer
{
    public function __construct(private readonly ChatService $chat) {}

    public function issue(SessionTokenModel $session, string $actor, string $room, string $operation = 'create'): array
    {
        abort_unless($operation === 'create', 403, 'Unsupported publication capability.');
        return $this->issueBundle($session, $actor, $room)['publisher'];
    }

    public function issueBundle(SessionTokenModel $session, string $actor, string $room): array
    {
        abort_unless((bool) config('services.chat.publication_capabilities_enabled', false), 404);
        abort_unless(Schema::hasColumn('session_tokens', 'revocation_state')
            && Schema::hasTable('chat_session_revocation_outbox'), 503,
            'Durable session revocation migration is required.');

        $session = SessionTokenModel::query()->whereKey($session->getKey())
            ->where('user_id', $actor)->first();
        abort_unless($session && $session->access_expires_at?->isFuture()
            && ! in_array($session->revocation_state, ['revoking', 'revoked'], true), 401, 'Active session required.');
        abort_unless($session->device_id !== null && $session->device_id !== '', 401, 'Active device required.');
        app(ChatSessionRevocationService::class)->recordChatAccess($session);

        $device = Devices::query()->where('user_id', $actor)
            ->where('device_token', $session->device_id)->first();
        abort_unless($device && (string) $device->status === 'active', 401, 'Active device required.');

        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $room), 422, 'Invalid room.');
        abort_unless(preg_match('/^[A-Za-z0-9:_-]{1,128}$/D', $actor), 422, 'Invalid actor.');

        $this->chat->room($room, $actor, true);
        abort_unless(! $this->chat->store->get("rooms/$room/blocked/$actor"), 403, 'Blocked accounts cannot publish.');
        abort_unless(! $this->chat->store->get("rooms/$room/banned/$actor"), 403, 'Banned accounts cannot publish.');

        $ttl = max(1, min((int) config('services.chat.publication_capability_ttl_seconds', 60), 120));
        $expires = min(now()->addSeconds($ttl)->valueOf(), $session->access_expires_at->valueOf());
        $sessionBinding = hash('sha256', $session->getKey().':'.$session->device_id);
        $nonce = Str::lower(Str::random(20));
        $publisher = 'cp-'.substr(hash('sha256', "$room:$actor:$sessionBinding:$nonce"), 0, 40);
        $base = [
            'actor' => $actor, 'room' => $room, 'session' => $sessionBinding,
            'publisher' => $publisher, 'expires_at' => $expires, 'revoked' => false,
        ];
        $roles = [];
        foreach ([
            'publisher' => ['operation' => 'create', 'scope' => 'create', 'identity' => $publisher],
            'coordinator' => ['operation' => 'lease', 'scope' => 'lease', 'identity' => 'coord-'.$publisher],
            'allocator' => ['operation' => 'allocate', 'scope' => 'allocate', 'identity' => 'id-'.$publisher],
        ] as $role => $spec) {
            $capability = ['actor'=>$base['actor'], 'room'=>$base['room'], 'operation'=>$spec['operation'], 'scope'=>$spec['scope'], 'publisher'=>$base['publisher'], 'expires_at'=>$base['expires_at'], 'revoked'=>false, 'session'=>$base['session']];
            $capability['proof'] = hash_hmac('sha256', $this->proofPayload($capability), (string) config('app.key'));
            $roles[$role] = $capability;
            $this->chat->store->update(["publication_capabilities/{$spec['identity']}" => $capability]);
        }
        return $roles;
    }

    private function proofPayload(array $capability): string
    {
        return implode('|', [$capability['actor'], $capability['room'], $capability['session'], $capability['operation'], $capability['publisher'], $capability['expires_at']]);
    }

    public function revoke(SessionTokenModel $session, string $actor, string $publisher): void
    {
        abort_unless((bool) config('services.chat.publication_capabilities_enabled', false), 404);
        $current = SessionTokenModel::query()->whereKey($session->getKey())
            ->where('user_id', $actor)->first();
        abort_unless($current, 403);
        $session = $current;
        $path = "publication_capabilities/$publisher";
        $capability = $this->chat->store->get($path);
        abort_unless(is_array($capability)
            && ($capability['actor'] ?? null) === $actor
            && ($capability['session'] ?? null) === hash('sha256', $session->getKey().':'.$session->device_id), 404);
        abort_if((bool) ($capability['revoked'] ?? false), 409, 'Capability is already revoked.');
        $capability['revoked'] = true;
        $capability['expires_at'] = 0;
        $this->chat->store->update([$path => $capability]);
    }
}
