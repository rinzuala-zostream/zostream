<?php

/** Usage: php scripts/fix-chat-message-read-rules.php [--apply] */

function patchChatMessageReadRules(array $current, array $fragment): array
{
    $rooms = $current['rules']['chat_v1']['rooms'] ?? [];
    $wildcards = array_values(array_filter(array_keys($rooms), fn ($key) => str_starts_with((string) $key, '$')));
    if (count($wildcards) > 1) {
        throw new RuntimeException('Multiple room wildcards found; review the live rules manually.');
    }
    $roomKey = $wildcards[0] ?? '$room';
    $messages = $rooms[$roomKey]['messages'] ?? [];
    $indexes = $messages['.indexOn'] ?? [];
    $indexes = is_string($indexes) ? [$indexes] : $indexes;
    if (! is_array($indexes) || ! is_string($fragment['.read'] ?? null)) {
        throw new RuntimeException('Unexpected rules structure; nothing was published.');
    }
    $messages['.read'] = str_replace('$room', $roomKey, $fragment['.read']);
    $messages['.indexOn'] = array_values(array_unique([...$indexes, 'cursor']));
    $current['rules']['chat_v1']['rooms'][$roomKey]['messages'] = $messages;

    return $current;
}

function runChatMessageReadRepair(): int
{
    require dirname(__DIR__).'/vendor/autoload.php';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    if (parse_url((string) config('firebase.database_url'), PHP_URL_HOST) !== 'zo-stream-f04ea-default-rtdb.firebaseio.com') {
        throw new RuntimeException('Unexpected database URL; refusing to change another database.');
    }
    $database = (new Kreait\Firebase\Factory)
        ->withServiceAccount((string) config('firebase.credentials'))
        ->withDatabaseUri((string) config('firebase.database_url'))
        ->createDatabase();
    $fragment = json_decode(file_get_contents(__DIR__.'/chat-message-read-rule.json'), true, 512, JSON_THROW_ON_ERROR);
    $before = $database->getRuleSet()->getRules();
    $after = patchChatMessageReadRules($before, $fragment);
    if ($before === $after) {
        echo "Live read rule already matches. Check lease, membership, blocked state and auth claims; nothing was changed.\n";

        return 2;
    }

    $directory = storage_path('app/private/firebase-rule-backups');
    if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
        throw new RuntimeException('Could not create the rules backup directory.');
    }
    $prefix = $directory.'/chat-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
    foreach (['before' => $before, 'after' => $after] as $suffix => $rules) {
        $path = $prefix.'-'.$suffix.'.json';
        if (file_put_contents($path, json_encode($rules, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", LOCK_EX) === false) {
            throw new RuntimeException('Could not save the rules backup; nothing was published.');
        }
        chmod($path, 0600);
    }
    echo "Backup: $prefix-before.json\nPrepared: $prefix-after.json\n";
    if (! in_array('--apply', $_SERVER['argv'], true)) {
        echo "Dry run only. Use --apply to publish the message read rule and cursor index.\n";

        return 0;
    }
    // Abort if another editor changed the rules while this patch was prepared.
    if ($database->getRuleSet()->getRules() !== $before) {
        throw new RuntimeException('Live rules changed during preparation. Run again to merge the current version.');
    }
    $database->updateRules(Kreait\Firebase\Database\RuleSet::fromArray($after));
    if ($database->getRuleSet()->getRules() !== $after) {
        throw new RuntimeException('Published rules could not be verified. Inspect Firebase Rules and the saved backup.');
    }
    echo "Published and verified chat message read rules. Other paths and write rules were preserved.\n";
    echo "Close and reopen Global Chat on the receiver to attach its listener.\n";

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        exit(runChatMessageReadRepair());
    } catch (Throwable $error) {
        // Never dump credential files, OAuth responses, or authenticated requests.
        fwrite(STDERR, 'Rules repair failed: '.$error->getMessage()."\n");
        exit(1);
    }
}
