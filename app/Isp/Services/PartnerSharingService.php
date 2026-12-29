<?php

namespace App\Isp\Services;

use App\Isp\Models\Customer;
use App\Isp\Models\Package;
use App\Isp\Models\PartnerAudit;
use App\Isp\Models\ServicePeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PartnerSharingService
{
    public function recordInitial(Customer $customer, ?int $actorId = null): void
    {
        if (! $customer->branch?->isSubBranch() || $customer->status !== 'active'
            || ! $customer->expires_at || $customer->expires_at->lt(today())) {
            return;
        }

        DB::transaction(function () use ($customer, $actorId): void {
            $locked = Customer::lockForUpdate()->findOrFail($customer->id);
            if (ServicePeriod::where('customer_id', $locked->id)->exists()) {
                return;
            }
            $end = today()->addDays(Customer::ACCESS_PERIOD_DAYS - 1);
            $locked->expires_at = $end;
            $locked->saveQuietly();
            $customer->expires_at = $end;
            $this->record($locked, today(), $end, $actorId);
        });
    }

    public function renew(Customer $customer, Package $package, string $requestKey, ?int $actorId): Customer
    {
        return DB::transaction(function () use ($customer, $package, $requestKey, $actorId): Customer {
            $locked = Customer::lockForUpdate()->findOrFail($customer->id);
            $existing = ServicePeriod::where('request_key', $requestKey)->first();
            if ($existing) {
                abort_unless($existing->customer_id === $locked->id, 422, 'Renewal reference already used.');

                return $locked;
            }
            $branch = $locked->branch;
            abort_unless($branch?->isSubBranch() && $branch->parentBranch?->isBandwidthOnly(), 422, 'Select a configured sub-branch.');
            if (! $package->is_active || ($branch->packages()->exists() && ! $branch->packages()->whereKey($package->id)->exists())) {
                throw ValidationException::withMessages(['package_id' => 'Select an active package available to this branch.']);
            }
            if ($locked->expires_at?->gte(today()) && (int) $locked->package_id !== $package->id) {
                throw ValidationException::withMessages(['package_id' => 'An active service must finish before renewing with a different package.']);
            }
            // An active period ends inclusively; the next one starts on the following day.
            $hasPeriod = ServicePeriod::where('customer_id', $locked->id)->exists();
            $start = $hasPeriod && $locked->expires_at?->gte(today()) ? $locked->expires_at->copy()->addDay() : today();
            $end = $start->copy()->addDays(Customer::ACCESS_PERIOD_DAYS - 1);
            $locked->package_id = $package->id;
            $locked->setRelation('package', $package);
            $this->record($locked, $start, $end, $actorId, $requestKey);
            $locked->expires_at = $end;
            // Manual suspension survives renewal; only the explicit restore action clears it.
            $locked->partnerServiceRenewal = true;
            $locked->save();
            $locked->partnerServiceRenewal = false;

            return $locked;
        });
    }

    private function record(Customer $customer, Carbon $start, Carbon $end, ?int $actorId, ?string $requestKey = null): void
    {
        $branch = $customer->branch;
        $package = $customer->package;
        if (! $branch?->parentBranch?->isBandwidthOnly() || ! $package
            || $branch->parent_share_percentage === null || (float) $package->price <= 0) {
            throw ValidationException::withMessages(['package_id' => 'A sub-branch requires a parent, sharing percentage and a payable package.']);
        }
        $value = (int) round((float) $package->price * 100);
        $parent = (int) round($value * (float) $branch->parent_share_percentage / 100);
        $period = ServicePeriod::firstOrCreate(['customer_id' => $customer->id, 'ends_on' => $end->toDateString()], [
            'parent_branch_id' => $branch->parent_branch_id, 'branch_id' => $branch->id,
            'created_by' => $actorId, 'customer_name' => $customer->name, 'username' => $customer->username,
            'package_name' => $package->name, 'request_key' => $requestKey,
            'starts_on' => $start->toDateString(), 'service_value' => $value / 100,
            'parent_percentage' => $branch->parent_share_percentage,
            'parent_share' => $parent / 100, 'branch_share' => ($value - $parent) / 100,
        ]);
        if ($period->wasRecentlyCreated) {
            PartnerAudit::create(['branch_id' => $branch->id, 'actor_id' => $actorId,
                'action' => 'service_period_created', 'details' => ['service_period_id' => $period->id,
                    'customer_id' => $customer->id, 'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString()]]);
        }
    }
}
