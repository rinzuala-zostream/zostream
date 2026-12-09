<?php

// Run on the retired backend's host after stopping old API/queue/scheduler
// processes. Default mode verifies connectivity without changing any data.
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kreait\Firebase\Database\RuleSet;
use Kreait\Firebase\Factory;

final class RetirementFailure extends RuntimeException {}

$options = getopt('', ['execute', 'backend-retired', 'backup-dir:']);
$execute = array_key_exists('execute', $options);
if ($execute && (! isset($options['backend-retired']) || empty($options['backup-dir']))) {
    fwrite(STDERR, "Execution requires --backend-retired and --backup-dir=/secure/path after stopping old writers.\n");
    exit(2);
}

try {
    DB::connection()->getPdo();
    echo "SQL connection verified; queue driver: ".config('queue.default').".\n";
    if ($execute && config('queue.default') !== 'database' && config('queue.default') !== 'sync') {
        throw new RetirementFailure('Retire serialized chat jobs in the configured external queue before SQL cleanup.');
    }
    $factory = (new Factory)->withServiceAccount(config('firebase.credentials'))
        ->withDatabaseUri(config('firebase.database_url'))
        ->withHttpClientOptions(\Kreait\Firebase\Http\HttpClientOptions::default()->withConnectTimeout(10)->withTimeout(120));
    $database = $factory->createDatabase();
    $rules = $database->getRuleSet()->jsonSerialize();
    $nodes = ['chat_v1', 'chat_publication_leaf_poc', 'chat_publication_poc', 'atomic_sibling_probe'];
    foreach ($nodes as $node) {
        $keys = $database->getReference($node)->getChildKeys();
        echo "$node: ".count($keys)." top-level children.\n";
    }
    if (! $execute) {
        echo "Inspection complete. No database or Firebase changes made.\n";
        exit(0);
    }
    // An ancestor grant cannot be overridden by a denied child rule.
    foreach (['.read', '.write'] as $permission) {
        if (! in_array($rules['rules'][$permission] ?? false, [false, 'false'], true)) {
            throw new RetirementFailure('Root Firebase access is broad; retire ancestor grants before cleanup.');
        }
    }
    $directory = rtrim($options['backup-dir'], '/');
    if (file_exists($directory) || ! mkdir($directory, 0700, true)) {
        throw new RetirementFailure('Use a new, private backup directory.');
    }
    $save = static function (string $name, mixed $value) use ($directory): void {
        $path = "$directory/$name.json";
        if (file_put_contents($path, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false) {
            throw new RetirementFailure('Backup write failed.');
        }
        chmod($path, 0600);
    };
    $save('firebase-rules', $rules);
    foreach ($nodes as $node) $save($node, $database->getReference($node)->getValue());
    if (Schema::hasTable('chat_session_revocation_outbox')) {
        $save('sql-revocation-outbox', DB::table('chat_session_revocation_outbox')->get());
    }
    if (Schema::hasTable('session_tokens') && Schema::hasColumn('session_tokens', 'chat_access_issued')) {
        $save('sql-session-chat-flags', DB::table('session_tokens')->select('id', 'chat_access_issued')->get());
    }
    if (Schema::hasTable('session_tokens') && Schema::hasColumn('session_tokens', 'revocation_state')) {
        $save('sql-revoked-sessions', DB::table('session_tokens')->whereIn('revocation_state', ['revoking', 'revoked'])->get());
    }
    $jobs = ['App\\Jobs\\DeliverChatPush', 'App\\Jobs\\PromoteChatPublication', 'App\\Jobs\\ProcessChatSessionRevocations'];
    foreach (['jobs', 'failed_jobs'] as $table) {
        if (Schema::hasTable($table)) $save("sql-$table", DB::table($table)->whereIn('payload->displayName', $jobs)->get());
    }
    // Modify the actual deployed rules, keeping all unrelated branches intact.
    // Keep explicit denials to ensure old client tokens cannot read retained backups.
    foreach ($nodes as $node) $rules['rules'][$node] = ['.read' => false, '.write' => false];
    $database->updateRules(RuleSet::fromArray($rules));
    foreach ($nodes as $node) {
        $database->getReference($node)->remove();
        if ($database->getReference($node)->getValue() !== null) throw new RetirementFailure('A retired writer is still active.');
    }
    $status = Artisan::call('migrate', [
        '--path' => 'database/migrations/2026_12_07_000002_remove_room_chat.php',
        '--force' => true,
    ]);
    if ($status !== 0) throw new RetirementFailure('SQL cleanup failed; inspect migration status and retry.');
    echo "Chat data removed. Recovery exports are stored privately in the requested directory.\n";
} catch (Throwable $error) {
    // Exception messages can contain connection credentials or service URLs.
    fwrite(STDERR, 'Cleanup stopped: '.($error instanceof RetirementFailure ? $error->getMessage() : get_class($error).' (code '.$error->getCode().')').". No further steps ran.\n");
    exit(1);
}
