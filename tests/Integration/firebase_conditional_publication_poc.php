<?php

declare(strict_types=1);

use Kreait\Firebase\Factory;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (getenv('FIREBASE_DATABASE_EMULATOR_HOST') !== '127.0.0.1:9002'
    || getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-zostream'
    || getenv('FIREBASE_CREDENTIALS')) {
    throw new RuntimeException('This POC must run without credentials against the pinned local demo emulator on port 9002.');
}

$uri = 'https://demo-zostream-default-rtdb.firebaseio.com';
$factory = (new Factory)->withProjectId('demo-zostream')->withDatabaseUri($uri)
    ->withDatabaseAuthVariableOverride(['uid' => 'zostream-publication-publisher']);
$db = $factory->createDatabase();
$root = $db->getReference();
$room = 'chat_publication_poc/rooms/proof';
$measures = [];

$expectDenied = static function (callable $operation, string $label): void {
    try {
        $operation();
    } catch (Throwable) {
        echo "$label: rejected\n";
        return;
    }
    throw new RuntimeException("Expected Firebase Security Rules to reject: $label");
};

$writeMutation = static function (int $version, string $messageId, string $body) use ($root, $room, &$measures): void {
    $updates = [
        "$room/version" => $version,
        "$room/commit" => ['version' => $version, 'message_id' => $messageId, 'event_key' => (string) $version],
        "$room/messages/$messageId" => ['body' => $body, 'version' => $version],
        "$room/events/$version" => ['message_id' => $messageId, 'version' => $version],
    ];
    $started = hrtime(true);
    try {
        $root->update($updates);
        $accepted = true;
    } catch (Throwable $e) {
        $accepted = false;
        throw $e;
    } finally {
        $measures[] = ['payload_bytes' => strlen(json_encode($updates, JSON_THROW_ON_ERROR)),
            'latency_ms' => round((hrtime(true) - $started) / 1_000_000, 2), 'accepted' => $accepted ?? false];
    }
};

// Emulator owner seeds this isolated test path. Production rules are unchanged.
$adminDatabase = (new Factory)->withProjectId('demo-zostream')->withDatabaseUri($uri)->createDatabase();
$admin = $adminDatabase->getReference();
$admin->getChild('chat_publication_poc')->remove();
$admin->update([
    "$room/version" => 0,
    "$room/commit" => ['version' => 0, 'message_id' => 'seed', 'event_key' => '0'],
    "$room/messages/seed" => ['body' => 'seed', 'version' => 0],
    "$room/events/0" => ['message_id' => 'seed', 'version' => 0],
]);

$writeMutation(1, 'worker-b', 'valid-current-version');
echo "valid-current-version: accepted\n";

$expectDenied(static fn () => $writeMutation(1, 'worker-a-stale', 'stale'), 'stale-atomic-publication');
$expectDenied(static fn () => $root->update(["$room/messages/omitted-guard" => ['body' => 'bypass']]), 'publication-with-guard-omitted');
$expectDenied(static fn () => $root->update([
    "$room/version" => 2,
    "$room/commit" => ['version' => 2, 'message_id' => 'omitted-event', 'event_key' => '2'],
    "$room/messages/omitted-event" => ['body' => 'incomplete', 'version' => 2],
]), 'publication-with-required-event-omitted');

$ordinary = (new Factory)->withProjectId('demo-zostream')->withDatabaseUri($uri)
    ->withDatabaseAuthVariableOverride(['uid' => 'ordinary-client'])->createDatabase()->getReference();
$expectDenied(static fn () => $ordinary->update(["$room/version" => 2]), 'ordinary-client-write');

$after = $adminDatabase->getReference('chat_publication_poc/rooms/proof')->getValue();
if ((int) ($after['version'] ?? -1) !== 1
    || isset($after['messages']['worker-a-stale'])
    || isset($after['messages']['omitted-guard'])
    || isset($after['messages']['omitted-event'])
    || isset($after['events'][2])) {
    throw new RuntimeException('Rejected writes left partial data in the room.');
}
echo "atomic-rejection: no stale or incomplete sibling writes\n";

// Demonstrate why unrestricted Admin SDK writers bypass the rule proof.
$admin->update(["$room/messages/unrestricted-admin-bypass" => ['body' => 'rules-bypassed']]);
if ($adminDatabase->getReference("$room/messages/unrestricted-admin-bypass")->getValue() === null) {
    throw new RuntimeException('Expected emulator owner/admin write to bypass Security Rules.');
}
echo "unrestricted-admin-writer: bypasses Security Rules (confirmed)\n";
$admin->getChild('chat_publication_poc')->remove();
echo json_encode(['measured_current_and_stale_updates' => $measures], JSON_THROW_ON_ERROR).PHP_EOL;
