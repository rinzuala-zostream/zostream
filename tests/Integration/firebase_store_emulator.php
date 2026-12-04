<?php

declare(strict_types=1);

use App\Services\Chat\FirebaseChatStore;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('FIREBASE_DATABASE_EMULATOR_HOST') !== '127.0.0.1:9000'
    || getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-zostream'
    || getenv('FIREBASE_CREDENTIALS')) {
    throw new RuntimeException('Set the pinned demo emulator environment and leave Firebase credentials unset.');
}

$store = $app->make(FirebaseChatStore::class);
$probe = 'publication_safety_poc/probe_'.bin2hex(random_bytes(8));

try {
    $before = $store->get($probe);
    if ($before !== null) {
        throw new RuntimeException('Random emulator probe path was unexpectedly occupied.');
    }

    $store->update([$probe => ['value' => 'emulator-write-readback']]);
    if ($store->get($probe.'/value') !== 'emulator-write-readback') {
        throw new RuntimeException('RTDB Emulator write/readback did not match.');
    }

    echo json_encode(['read_before' => $before, 'write_readback' => 'passed', 'transport' => 'kreait-php-rtdb-emulator'], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $store->update([$probe => null]);
}
