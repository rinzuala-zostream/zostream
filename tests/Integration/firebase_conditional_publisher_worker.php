<?php

declare(strict_types=1);

use Kreait\Firebase\Factory;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (getenv('FIREBASE_DATABASE_EMULATOR_HOST') !== '127.0.0.1:9002'
    || getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-zostream'
    || getenv('FIREBASE_CREDENTIALS')) {
    exit(20);
}

$messageId = $argv[1] ?? '';
if (! preg_match('/^[a-z0-9-]{1,50}$/', $messageId)) {
    exit(21);
}

try {
    $root = (new Factory)->withProjectId('demo-zostream')
        ->withDatabaseUri('https://demo-zostream-default-rtdb.firebaseio.com')
        ->withDatabaseAuthVariableOverride(['uid' => 'zostream-publication-publisher'])
        ->createDatabase()->getReference();
    $room = 'chat_publication_poc/rooms/concurrent';
    $root->update([
        "$room/version" => 1,
        "$room/commit" => ['version' => 1, 'message_id' => $messageId, 'event_key' => '1'],
        "$room/messages/$messageId" => ['body' => 'concurrent', 'version' => 1],
        "$room/events/1" => ['message_id' => $messageId, 'version' => 1],
    ]);
    exit(0);
} catch (Throwable) {
    exit(3);
}
