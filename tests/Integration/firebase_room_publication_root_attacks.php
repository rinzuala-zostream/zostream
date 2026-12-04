<?php

declare(strict_types=1);

use Kreait\Firebase\Factory;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (getenv('FIREBASE_DATABASE_EMULATOR_HOST') !== '127.0.0.1:9002'
    || getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-zostream'
    || getenv('FIREBASE_CREDENTIALS')) {
    throw new RuntimeException('Run only without credentials against demo-zostream RTDB Emulator port 9002.');
}

$uri = 'https://demo-zostream-default-rtdb.firebaseio.com';
$admin = (new Factory)->withProjectId('demo-zostream')->withDatabaseUri($uri)->createDatabase()->getReference();
$publisher = (new Factory)->withProjectId('demo-zostream')->withDatabaseUri($uri)
    ->withDatabaseAuthVariableOverride(['uid' => 'zostream-publication-publisher'])->createDatabase()->getReference();
$room = 'chat_publication_poc/rooms/proof';
$other = 'chat_publication_poc/rooms/other';

$seed = static function () use ($admin, $room, $other): void {
    $admin->getChild('chat_publication_poc')->remove();
    $admin->update([
        "$room/version" => 0,
        "$room/commit" => ['version' => 0, 'message_id' => 'seed', 'event_key' => '0'],
        "$room/messages/seed" => ['body' => 'seed-body', 'version' => 0],
        "$room/messages/older" => ['body' => 'must-remain', 'version' => 0],
        "$room/events/0" => ['message_id' => 'seed', 'version' => 0],
        "$room/members/bob" => ['active' => false],
        "$room/blocked/bob" => ['blocked_by' => 'alice'],
        "$room/read_state/bob" => ['cursor' => 4, 'revision' => 1],
        "$room/requests/bob/old" => ['message_id' => 'old-id'],
        "$room/commits/0000" => ['kind' => 'old-commit'],
        "$room/unread_events/0000" => ['message_id' => 'seed'],
        "$room/change_events/0000" => ['message_id' => 'seed'],
        "$room/outbox/old" => ['status' => 'pending'],
        "$other/version" => 0,
        "$other/commit" => ['version' => 0, 'message_id' => 'other-seed', 'event_key' => '0'],
        "$other/messages/other-seed" => ['body' => 'other-seed', 'version' => 0],
        "$other/events/0" => ['message_id' => 'other-seed', 'version' => 0],
    ]);
};

$bundle = static function (string $id, bool $includeEvent = true, string $type = 'send') use ($room): array {
    $updates = [
        "$room/version" => 1,
        "$room/commit" => ['version' => 1, 'message_id' => $id, 'event_key' => '1', 'mutation_type' => $type],
        "$room/messages/$id" => ['body' => 'valid-body', 'version' => 1],
    ];
    if ($includeEvent) {
        $updates["$room/events/1"] = ['message_id' => $id, 'version' => 1];
    }

    return $updates;
};

$cases = [
    'delete_unrelated_history' => static fn () => ["$room/messages/older" => null],
    'replace_messages_collection' => static fn () => [],
    'modify_unrelated_history' => static fn () => ["$room/messages/older/body" => 'tampered'],
    'restore_unauthorized_membership' => static fn () => ["$room/members/bob/active" => true],
    'remove_block' => static fn () => ["$room/blocked/bob" => null],
    'modify_another_users_read_state' => static fn () => ["$room/read_state/bob/cursor" => 999],
    'modify_unrelated_request_mapping' => static fn () => ["$room/requests/bob/old/message_id" => 'stolen'],
    'overwrite_old_commit' => static fn () => ["$room/commits/0000/kind" => 'overwritten'],
    'delete_old_event' => static fn () => ["$room/events/0" => null],
    'add_unexpected_path' => static fn () => ["$room/arbitrary/admin" => true],
    'omit_unread_event' => static fn () => ["$room/unread_events/0001" => null],
    'omit_change_event' => static fn () => ["$room/change_events/0001" => null],
    'omit_idempotency_mapping' => static fn () => ["$room/requests/alice/op-1" => null],
    'omit_outbox_intent' => static fn () => ["$room/outbox/new" => null],
    'unauthorized_mutation_type' => static fn () => ["$room/commit/mutation_type" => 'ban_member'],
];

foreach ($cases as $name => $extra) {
    $seed();
    $updates = $bundle('new-'.$name, true, $name === 'unauthorized_mutation_type' ? 'ban_member' : 'send');
    if ($name === 'replace_messages_collection') {
        $updates = $bundle('replacement', true);
        unset($updates["$room/messages/replacement"]);
        $updates["$room/messages"] = ['replacement' => ['body' => 'replacement', 'version' => 1]];
    }
    if ($name !== 'unauthorized_mutation_type') {
        $updates += $extra();
    }
    try {
        if ($name === 'replace_messages_collection') {
            $publisher->update([$room => [
                'version' => 1,
                'commit' => ['version' => 1, 'message_id' => 'replacement', 'event_key' => '1'],
                'messages' => ['replacement' => ['body' => 'replacement', 'version' => 1]],
                'events' => ['0' => ['message_id' => 'seed', 'version' => 0], '1' => ['message_id' => 'replacement', 'version' => 1]],
            ]]);
        } else {
            $publisher->update($updates);
        }
        echo "$name: ACCEPTED\n";
    } catch (Throwable $e) {
        echo "$name: REJECTED\n";
    }
    if ($name === 'replace_messages_collection') {
        echo 'seed_after_collection_replacement: '.json_encode($admin->getChild($room.'/messages/seed')->getValue())."\n";
    }
}

$seed();
$twoRoomBundle = $bundle('new-cross-room');
$twoRoomBundle += [
    "$other/version" => 1,
    "$other/commit" => ['version' => 1, 'message_id' => 'publisher-cross-room', 'event_key' => '1'],
    "$other/messages/publisher-cross-room" => ['body' => 'cross-room', 'version' => 1],
    "$other/events/1" => ['message_id' => 'publisher-cross-room', 'version' => 1],
];
try {
    $publisher->update($twoRoomBundle);
    echo "mutation_of_second_room: ACCEPTED\n";
} catch (Throwable) {
    echo "mutation_of_second_room: REJECTED\n";
}

$admin->getChild('chat_publication_poc')->remove();
