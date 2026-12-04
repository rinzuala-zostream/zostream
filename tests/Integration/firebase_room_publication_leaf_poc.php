<?php

declare(strict_types=1);

use Kreait\Firebase\Factory;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (getenv('FIREBASE_DATABASE_EMULATOR_HOST') !== '127.0.0.1:9003'
    || getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-zostream'
    || getenv('FIREBASE_CREDENTIALS')) {
    throw new RuntimeException('Run only without credentials against demo-zostream RTDB Emulator port 9003.');
}

$uri = 'https://demo-zostream-default-rtdb.firebaseio.com';
$factory = static fn (string $identity) => (new Factory)->withProjectId('demo-zostream')
    ->withDatabaseUri($uri)->withDatabaseAuthVariableOverride(['uid' => $identity])->createDatabase()->getReference();
$owner = (new Factory)->withProjectId('demo-zostream')->withDatabaseUri($uri)->createDatabase()->getReference();
$publisher = $factory('chat-room-publisher-alice-sess');
$coordinator = $factory('chat-room-coordinator');
$projection = $factory('chat-projection-worker');
$readWriter = $factory('chat-read-state-writer-alice-sess');
$client = $factory('ordinary-client');
$base = 'chat_publication_leaf_poc';
$room = "$base/rooms/alpha";
$set = static fn ($store, string $path, mixed $value) => $store->update([$path => $value]);
$read = static function ($store, string $path): mixed {
    $value = $store->getValue();
    foreach (explode('/', $path) as $part) {
        if (! is_array($value) || ! array_key_exists($part, $value)) {
            return null;
        }
        $value = $value[$part];
    }

    return $value;
};

$seed = static function (array $overrides = []) use ($owner, $base, $room): void {
    $owner->getChild($base)->remove();
    $now = now()->valueOf();
    $initial = [
        "$room/state" => ['active' => true, 'can_send' => true, 'sync_cursor' => 100, 'expires_at' => $now + 3_600_000],
        "$room/members/alice" => ['active' => true, 'can_send' => true],
        "$room/members/bob" => ['active' => false, 'can_send' => false],
        "$room/blocked/alice" => null,
        "$room/lease" => ['fence' => 5, 'expires_at' => $now + 60_000],
        "$base/access/alice/sess" => ['expires_at' => $now + 3_600_000],
        "$base/publisher_actors/chat-room-publisher-alice-sess" => ['actor_uid' => 'alice', 'session_id' => 'sess'],
        "$base/read_actors/chat-read-state-writer-alice-sess" => ['actor_uid' => 'alice', 'session_id' => 'sess'],
        "$room/messages/old-1" => [
            'id' => 'old-1', 'kind' => 'message', 'sender_id' => 'bob', 'session_id' => 'sess',
            'client_op_id' => 'old-op', 'body' => 'historical', 'cursor' => 99, 'publication_fence' => 4,
        ],
        "$room/requests/alice/op-old" => [
            'actor_uid' => 'alice', 'request_id' => 'op-old', 'message_id' => 'old-1',
            'request_hash' => 'old-hash', 'session_id' => 'sess', 'publication_fence' => 4,
        ],
        "$room/commits/old-1" => ['message_id' => 'old-1'],
        "$room/unread_events/old-1" => ['message_id' => 'old-1'],
        "$room/change_events/old-1" => ['message_id' => 'old-1'],
        "$room/read_state/alice" => ['uid' => 'alice', 'cursor' => 4, 'revision' => 1],
    ];
    $owner->update($initial);
    if ($overrides !== []) {
        $owner->update($overrides);
    }
};

$reserve = static function (string $requestId, string $messageId, string $uid = 'alice', string $sessionId = 'sess') use ($publisher, $room): void {
    $publisher->update(["$room/requests/$uid/$requestId" => [
        'actor_uid' => $uid,
        'request_id' => $requestId,
        'message_id' => $messageId,
        'request_hash' => 'hash-'.$requestId,
        'session_id' => $sessionId,
        'publication_fence' => 5,
    ]]);
};

$message = static function (string $id, string $requestId = 'op-1', string $uid = 'alice', string $sessionId = 'sess', int $fence = 5): array {
    return [
        'id' => $id, 'kind' => 'message', 'sender_id' => $uid, 'session_id' => $sessionId,
        'client_op_id' => $requestId, 'body' => 'new body', 'cursor' => 101, 'publication_fence' => $fence,
    ];
};

$expect = static function (string $label, callable $operation, bool $shouldPass): void {
    try {
        $operation();
        $passed = true;
    } catch (Throwable) {
        $passed = false;
    }
    if ($passed !== $shouldPass) {
        throw new RuntimeException("Unexpected Rules result for $label; expected ".($shouldPass ? 'accept' : 'reject'));
    }
    echo $label.': '.($passed ? 'ACCEPTED' : 'REJECTED')."\n";
};

// A transaction-like request reservation establishes a unique idempotency key
// before publication. The message leaf rule requires the matching reservation.
$seed();
$reserve('op-1', '101');
$expect('valid_reserved_message_create', static fn () => $publisher->update(["$room/messages/101" => $message('101')]), true);
$expect('duplicate_request_reservation', static fn () => $reserve('op-1', '102'), false);
$expect('projection_can_write_unread_projection', static fn () => $projection->update(["$room/unread_events/101" => ['message_id' => '101', 'cursor' => 101]]), true);
$expect('projection_can_write_change_projection', static fn () => $projection->update(["$room/change_events/101" => ['message_id' => '101', 'cursor' => 101]]), true);
$expect('projection_can_write_commit_metadata', static fn () => $projection->update(["$room/commits/101" => ['message_id' => '101', 'kind' => 'created']]), true);

$seed();
$reserve('op-1', '101');
$expect('atomic_message_plus_history_delete_rejected', static fn () => $publisher->update([
    "$room/messages/101" => $message('101'),
    "$room/messages/old-1" => null,
]), false);
$expect('atomic_rejection_leaves_no_new_message', static fn () => $read($owner, "$room/messages/101") === null, true);
$expect('atomic_rejection_preserves_old_message', static fn () => $read($owner, "$room/messages/old-1/body") === 'historical', true);

// Each case starts from immutable synthetic history and valid live authority.
$attack = static function (string $label, callable $operation) use ($seed, $reserve, $expect): void {
    $seed();
    $reserve('op-1', '101');
    $expect($label, $operation, false);
};

$attack('delete_unrelated_message', static fn () => $publisher->update(["$room/messages/old-1" => null]));
$expect('history_remains_after_delete_attack', static fn () => $read($owner, "$room/messages/old-1/body") === 'historical', true);

$seed();
$expect('replace_messages_collection', static fn () => $publisher->update(["$room/messages" => ['101' => $message('101')]]), false);
$expect('old_history_survives_collection_replacement', static fn () => $read($owner, "$room/messages/old-1/body") === 'historical', true);

$attack('modify_unrelated_message', static fn () => $publisher->update(["$room/messages/old-1/body" => 'tampered']));
$attack('restore_unauthorized_membership', static fn () => $publisher->update(["$room/members/bob/active" => true]));
$attack('remove_block', static fn () => $publisher->update(["$room/blocked/alice" => null]));
$attack('modify_another_read_state', static fn () => $publisher->update(["$room/read_state/alice/cursor" => 999]));
$attack('modify_existing_request_mapping', static fn () => $publisher->update(["$room/requests/alice/op-old/message_id" => 'stolen']));
$attack('overwrite_old_commit', static fn () => $publisher->update(["$room/commits/old-1" => ['message_id' => 'stolen']]));
$attack('delete_old_event', static fn () => $publisher->update(["$room/unread_events/old-1" => null]));
$attack('write_unexpected_path', static fn () => $publisher->update(["$room/arbitrary/value" => 'unexpected']));
$attack('publish_without_idempotency_reservation', static fn () => $publisher->update(["$room/messages/102" => $message('102', 'missing-op')]));
$attack('publish_to_another_room', static fn () => $publisher->update(["$base/rooms/beta/messages/101" => $message('101')]));
$attack('moderation_type_as_message', static fn () => $publisher->update(["$room/messages/101" => array_merge($message('101'), ['kind' => 'ban_member'])]));
$attack('projection_writer_cannot_publish_message', static fn () => $projection->update(["$room/messages/102" => $message('102')]));
$attack('coordinator_cannot_publish_message', static fn () => $coordinator->update(["$room/messages/102" => $message('102')]));
$attack('ordinary_client_cannot_publish_message', static fn () => $client->update(["$room/messages/102" => $message('102')]));

// A stale writer's fencing epoch is rejected after a new epoch is installed.
$seed();
$reserve('op-1', '101');
$coordinator->update(["$room/lease" => ['fence' => 6, 'expires_at' => now()->valueOf() + 60_000]]);
$expect('stale_fence_message_rejected', static fn () => $publisher->update(["$room/messages/101" => $message('101')]), false);

// Current room/session authorization is evaluated when the leaf is committed.
$seed(["$room/members/alice/active" => false]);
$expect('removed_member_cannot_reserve', static fn () => $reserve('op-1', '101'), false);
$seed(["$room/members/alice/can_send" => false]);
$expect('cannot_send_member_rejected', static fn () => $reserve('op-1', '101'), false);
$seed(["$room/blocked/alice" => ['blocked_by' => 'moderator']]);
$expect('blocked_member_rejected', static fn () => $reserve('op-1', '101'), false);
$seed(["$room/state/active" => false]);
$expect('closed_room_rejected', static fn () => $reserve('op-1', '101'), false);
$seed(["$room/state/expires_at" => now()->valueOf() - 1]);
$expect('expired_private_room_rejected', static fn () => $reserve('op-1', '101'), false);
$seed(["$room/state/expires_at" => now()->valueOf() - 1, "$room/state/watch_active" => true]);
$expect('watch_together_expiry_exception', static fn () => $reserve('op-1', '101'), true);
$seed(["$base/access/alice/sess/expires_at" => now()->valueOf() - 1]);
$expect('expired_session_rejected', static fn () => $reserve('op-1', '101'), false);

// Read-state is an independently-scoped monotonic leaf. Neither lower cursors
// nor cursors beyond the committed room watermark are accepted.
$seed();
$expect('read_cursor_monotonic_advance', static fn () => $readWriter->update(["$room/read_state/alice" => ['uid' => 'alice', 'cursor' => 5, 'revision' => 2, 'session_id' => 'sess']]), true);
$seed();
$expect('stale_read_cursor_rejected', static fn () => $readWriter->update(["$room/read_state/alice" => ['uid' => 'alice', 'cursor' => 3, 'revision' => 2, 'session_id' => 'sess']]), false);
$seed();
$expect('read_cursor_above_room_high_water_rejected', static fn () => $readWriter->update(["$room/read_state/alice" => ['uid' => 'alice', 'cursor' => 101, 'revision' => 2, 'session_id' => 'sess']]), false);
$expect('read_writer_cannot_change_other_user', static fn () => $readWriter->update(["$room/read_state/bob" => ['uid' => 'bob', 'cursor' => 1, 'revision' => 1, 'session_id' => 'sess']]), false);

$owner->getChild($base)->remove();
