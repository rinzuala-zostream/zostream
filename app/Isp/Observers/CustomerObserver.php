<?php

namespace App\Isp\Observers;

use App\Isp\Models\Branch;
use App\Isp\Models\Customer;
use App\Isp\Models\PartnerAudit;
use App\Isp\Services\PartnerSharingService;
use App\Isp\Services\RadiusService;

class CustomerObserver
{
    private const RADIUS_FIELDS = [
        'router_id',
        'branch_id',
        'package_id',
        'username',
        'password',
        'status',
        'expires_at',
    ];

    public function __construct(private readonly RadiusService $radius) {}

    public function creating(Customer $customer): void
    {
        if ($customer->branch?->isSubBranch()) {
            if (! $customer->branch->parentBranch?->isBandwidthOnly() || ! $customer->package?->is_active
                || (float) $customer->package->price <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['package_id' => 'Select a payable active package and a configured parent partner.']);
            }
            $customer->expires_at = today()->addDays(Customer::ACCESS_PERIOD_DAYS - 1);
        }
    }

    public function updating(Customer $customer): void
    {
        $oldBranchId = $customer->getOriginal('branch_id');
        $oldBranch = $customer->isDirty('branch_id') ? ($oldBranchId ? Branch::find($oldBranchId) : null) : $customer->branch;
        $newBranch = $customer->isDirty('branch_id') && $customer->branch_id ? Branch::find($customer->branch_id) : null;
        if ($customer->isDirty('branch_id') && ($oldBranch?->isSubBranch() || $newBranch?->isSubBranch())) {
            throw \Illuminate\Validation\ValidationException::withMessages(['branch_id' => 'Sub-branch customers must retain their branch and sharing history.']);
        }
        if ($oldBranch?->isSubBranch() && $customer->isDirty(['package_id', 'expires_at']) && ! $customer->partnerServiceRenewal) {
            throw \Illuminate\Validation\ValidationException::withMessages(['expires_at' => 'Use partner service renewal to change the package or validity.']);
        }
    }

    public function saved(Customer $customer): void
    {
        if ($customer->wasRecentlyCreated || $customer->wasChanged('status')) {
            app(PartnerSharingService::class)->recordInitial($customer, auth('isp')->id());
        }
        if ($customer->branch?->isSubBranch() && $customer->wasChanged(['status', 'package_id', 'expires_at'])) {
            PartnerAudit::create(['branch_id' => $customer->branch_id, 'actor_id' => auth('isp')->id(),
                'action' => 'customer_service_updated', 'details' => ['customer_id' => $customer->id,
                    'before' => array_intersect_key($customer->getOriginal(), array_flip(['status', 'package_id', 'expires_at'])),
                    'after' => $customer->only(['status', 'package_id', 'expires_at'])]]);
        }
        if (! $customer->wasRecentlyCreated && ! $customer->wasChanged(self::RADIUS_FIELDS)) {
            return;
        }

        if ($customer->wasChanged('username')) {
            $this->radius->deleteUsername((string) $customer->getOriginal('username'));
        }

        // Database synchronization must never depend on an administrator
        // remembering to click Sync. REST disconnection is left to the
        // explicit suspend action so imports and background writes stay fast.
        $this->radius->syncCustomer($customer, disconnectSuspended: false);
    }

    public function deleted(Customer $customer): void
    {
        if ($customer->branch?->isSubBranch()) {
            PartnerAudit::create(['branch_id' => $customer->branch_id, 'actor_id' => auth('isp')->id(),
                'action' => 'customer_deleted', 'details' => ['customer_id' => $customer->id, 'username' => $customer->username]]);
        }
        $this->radius->deleteCustomer($customer);
    }
}
