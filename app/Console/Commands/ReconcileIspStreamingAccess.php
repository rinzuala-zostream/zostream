<?php

namespace App\Console\Commands;

use App\Isp\Services\SharedSubscriptionAccess;
use App\Models\New\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReconcileIspStreamingAccess extends Command
{
    protected $signature = 'isp:reconcile-streaming-access';

    protected $description = 'Reconcile paid and ISP benefits into one effective subscription per device type.';

    public function handle(SharedSubscriptionAccess $access): int
    {
        $failed = 0;
        Subscription::whereIn('id', DB::table('n_subscription_grants')->select('subscription_id')->where('kind', 'isp'))
            ->whereNotNull('isp_access')->eachById(function (Subscription $subscription) use ($access, &$failed): void {
                try {
                    $access->reconcile($subscription);
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                    $this->warn('ISP streaming reconciliation failed for subscription '.$subscription->id);
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
