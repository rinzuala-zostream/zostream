<?php

namespace App\Console\Commands;

use App\Services\PpvOwnerLedger;
use App\Services\PpvOwnerSettlements;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncPpvOwnerSettlements extends Command
{
    protected $signature = 'ppv:owner-settlements';

    protected $description = 'Create scheduled owner settlement periods and issue invoices for completed periods.';

    public function handle(PpvOwnerLedger $ledger, PpvOwnerSettlements $settlements): int
    {
        if (! Schema::hasTable('ppv_owner_schedules')) {
            $this->warn('Run the PPV owner settlement migrations first.');

            return self::FAILURE;
        }
        $failed = false;
        DB::table('ppv_owner_schedules')->orderBy('scope_key')->chunk(100, function ($schedules) use ($ledger, $settlements, &$failed) {
            foreach ($schedules as $schedule) {
                try {
                    $ledger->lockedKey($schedule->scope_key, fn ($scope) => $settlements->refresh($scope));
                } catch (Throwable $e) {
                    $failed = true;
                    report($e);
                    $this->error('Could not update '.$schedule->scope_key.'. Check the application log.');
                }
            }
        });
        if (! $failed) {
            $this->info('PPV owner settlement periods and invoices are up to date.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
