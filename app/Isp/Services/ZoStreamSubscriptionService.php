<?php

namespace App\Isp\Services;

use App\Http\Controllers\CashFreeController;
use App\Isp\Models\Customer;
use App\Isp\Models\Package;
use App\Models\New\Plan;
use App\Models\UserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ZoStreamSubscriptionService
{
    private const COMPLIMENTARY_PLAN_IDS = [22, 24];

    public function createOrder(Customer $customer, ?Package $package = null): array
    {
        $customer->loadMissing(['package', 'branch']);
        if ($customer->branch?->isSubBranch()) {
            throw new RuntimeException('Sub-branch customers use partner service renewals, not customer checkout.');
        }
        $package ??= $customer->package;
        if (! $package || (float) $package->price <= 0) {
            throw new RuntimeException('The customer does not have a payable package.');
        }
        $packageAmount = (float) $package->price;
        $ottDeduction = $package->includesZoStream() ? max(0, (float) ($customer->branch?->ott_deduction ?? 0)) : 0;
        $operatorPercentage = min(100, max(0, (float) ($customer->branch?->operator_percentage
            ?? config('services.zostream_subscription.operator_percentage', 20))));
        if ($customer->branch?->isBandwidthOnly()) {
            $ottDeduction = 0;
            $operatorPercentage = 0;
        }
        $distributableAmount = $packageAmount - $ottDeduction;
        $operatorCommission = $distributableAmount * ($operatorPercentage / 100);
        $wifiShare = $distributableAmount - $operatorCommission;
        $payableAmount = $wifiShare + $ottDeduction;
        if ($payableAmount <= 0) {
            throw new RuntimeException('The package amount must be greater than the OTT deduction.');
        }
        // ISP checkout owns its own entitlement; never merge it into a retail purchase.
        return $this->createInternetOrder($customer, $payableAmount);
    }

    private function createInternetOrder(Customer $customer, float $amount): array
    {
        $billingPhone = substr(preg_replace('/\D+/', '', (string) $customer->phone) ?: '', -10);
        if (strlen($billingPhone) !== 10) {
            $billingPhone = substr(preg_replace('/\D+/', '', (string) auth('isp')->user()?->phone) ?: '', -10);
        }
        if (strlen($billingPhone) !== 10) {
            throw new RuntimeException('Cashfree needs a payer phone. You can continue with a manual payment without adding a customer phone.');
        }
        $request = new Request([
            'order_id' => 'isp_net_'.Str::lower((string) Str::ulid()),
            'order_amount' => round($amount, 2),
            'order_currency' => 'INR',
            'customer_details' => [
                'customer_id' => 'isp_customer_'.$customer->id,
                'customer_phone' => $billingPhone,
                'customer_name' => $customer->name,
            ],
            'order_meta' => ['notify_url' => route('isp.cashfree.webhook')],
            'order_note' => 'ISP internet renewal',
        ]);
        $request->headers->set('X-CF-Env', (string) config('cashfree.env', 'SANDBOX'));
        $response = app(CashFreeController::class)->createOrder($request);
        $data = $response->getData(true);
        if (! $response->isSuccessful() || data_get($data, 'status') !== 'success'
            || blank(data_get($data, 'data.order_id')) || blank(data_get($data, 'data.payment_session_id'))) {
            throw new RuntimeException('Internet payment order creation failed.');
        }
        $order = data_get($data, 'data.raw', []);
        if ((int) round(((float) ($order['order_amount'] ?? 0)) * 100) !== (int) round($amount * 100)
            || strtoupper((string) ($order['order_currency'] ?? '')) !== 'INR') {
            throw new RuntimeException('Cashfree returned an unexpected amount or currency.');
        }

        return [
            'status' => 'success',
            'cashfree_order' => $order + ['order_id' => data_get($data, 'data.order_id')],
            'payment_session_id' => data_get($data, 'data.payment_session_id'),
        ];
    }

    public function phoneWarning(Customer $customer): ?string
    {
        if (! $customer->package?->includesZoStream()) {
            return null;
        }
        $phone = substr(preg_replace('/\D+/', '', (string) $customer->phone) ?: '', -10);

        return strlen($phone) === 10 ? null
            : 'Customer phone number is missing or invalid. Internet can continue, but Zo Stream Mobile/TV access was not activated.';
    }

    private function adoptUnmixedLegacyAccess(Customer $customer): void
    {
        $phone = substr(preg_replace('/\D+/', '', (string) $customer->phone) ?: '', -10);
        if (strlen($phone) !== 10) return;
        $user = UserModel::where('auth_phone', $phone)->first();
        if (! $user) return;
        $lifecycle = app(\App\Services\SubscriptionLifecycleService::class);
        $lifecycle->lockAccount((string) $user->uid);
        $legacy = DB::table('n_subscription_grants')->where('user_id', $user->uid)
            ->where('source', 'isp_complimentary')->get()->groupBy('subscription_id');
        foreach ($legacy as $subscriptionId => $grants) {
            // Older ISP benefits could be merged with retail access. Only adopt a row
            // created entirely by this customer, with no previous or later paid grant.
            if ($grants->sortBy('id')->first()->previous_expiry !== null) continue;
            if (DB::table('n_subscription_grants')->where('subscription_id', $subscriptionId)
                ->where('source', '!=', 'isp_complimentary')->exists()) continue;
            $belongs = $grants->every(function ($grant) use ($customer): bool {
                $expiry = \Carbon\Carbon::parse($grant->grant_end)->startOfDay()->toDateTimeString();
                return hash_equals($grant->activation_key,
                    hash('sha256', 'isp:'.$customer->id.':'.$grant->plan_id.':'.$expiry));
            });
            if (! $belongs) continue;
            $subscription = \App\Models\New\Subscription::lockForUpdate()->find($subscriptionId);
            if (! $subscription) continue;
            $lifecycle->record($subscription, hash('sha256', 'isp-owner:'.$customer->id.':'.$subscriptionId),
                'isp_customer:'.$customer->id, 'isp', null, $subscription->start_at,
                null, reason: 'Verified exclusive legacy ISP ownership');
        }
    }

    public function deactivateCustomerAccess(Customer $customer): void
    {
        // Ownership comes from our ledger, never from the phone or plan alone.
        // Legacy grants sharing a paid row are deliberately left untouched.
        if (! $customer->id) return;

        DB::transaction(function () use ($customer): void {
            if ($customer->getRawOriginal('phone') && $customer->getRawOriginal('phone') !== $customer->phone) {
                $previous = clone $customer;
                $previous->phone = $customer->getRawOriginal('phone');
                $this->adoptUnmixedLegacyAccess($previous);
            }
            $this->adoptUnmixedLegacyAccess($customer);
            $grants = DB::table('n_subscription_grants')
                ->where('source', 'isp_customer:'.$customer->id)->where('kind', 'isp')
                ->select('user_id', 'subscription_id')->distinct()->get();
            foreach ($grants->groupBy('user_id') as $userId => $owned) {
                app(\App\Services\SubscriptionLifecycleService::class)->lockAccount((string) $userId);
                foreach (\App\Models\New\Subscription::whereIn('id', $owned->pluck('subscription_id'))->lockForUpdate()->get() as $subscription) {
                    app(SharedSubscriptionAccess::class)->disableCustomer($subscription, $customer->id);
                }
            }
        }, 3);
    }

    public function activateComplimentaryAccess(Customer $customer): array
    {
        $empty = ['user_id' => null, 'user_created' => false, 'subscriptions' => []];
        if (! $customer->package?->includesZoStream()) {
            $this->deactivateCustomerAccess($customer);
            return $empty;
        }
        if ($customer->status !== 'active' || ! $customer->expires_at || $customer->expires_at->lt(today())) {
            $this->deactivateCustomerAccess($customer);
            return $empty;
        }
        if ($warning = $this->phoneWarning($customer)) {
            $this->deactivateCustomerAccess($customer);
            return $empty + ['warning' => $warning];
        }
        if (! $customer->id) {
            throw new RuntimeException('Save the ISP customer before activating Zo Stream access.');
        }
        abort_unless(config('subscriptions.grants_enabled', true), 503, 'Subscription activation is temporarily unavailable.');
        $phone = substr(preg_replace('/\D+/', '', (string) $customer->phone), -10);
        $plans = Plan::whereIn('id', self::COMPLIMENTARY_PLAN_IDS)->where('is_active', true)->get()->keyBy('id');
        $missing = collect(self::COMPLIMENTARY_PLAN_IDS)->reject(fn (int $id): bool => $plans->has($id));
        if ($missing->isNotEmpty()) {
            throw new RuntimeException('Required ZoStream Mobile/TV plans are unavailable: '.$missing->implode(', ').'.');
        }

        return DB::transaction(function () use ($customer, $phone, $plans): array {
            // Disable only this customer's old ISP rows, including an old phone association.
            $this->deactivateCustomerAccess($customer);
            $user = UserModel::where('auth_phone', $phone)->lockForUpdate()->first();
            $userCreated = false;
            if (! $user) {
                $user = UserModel::create([
                    'uid' => (string) Str::uuid(), 'auth_phone' => $phone,
                    'name' => $customer->name, 'created_date' => now()->format('M d, Y h:i:s a'),
                    'device_name' => 'ZoStream ISP', 'isACActive' => true,
                    'isAccountComplete' => false, 'is_auth_phone_active' => true,
                ]);
                $userCreated = true;
            }
            $lifecycle = app(\App\Services\SubscriptionLifecycleService::class);
            $lifecycle->lockAccount((string) $user->uid);
            $subscriptions = [];
            foreach (self::COMPLIMENTARY_PLAN_IDS as $planId) {
                $plan = $plans->get($planId);
                $source = 'isp_customer:'.$customer->id;
                $ownedId = DB::table('n_subscription_grants')->where('source', $source)->where('kind', 'isp')
                    ->where('user_id', $user->uid)->where('device_type', $plan->device_type)->latest('id')->value('subscription_id');
                $candidates = \App\Models\New\Subscription::where('user_id', $user->uid)->where('is_active', true)
                    ->where('end_at', '>=', today())
                    ->whereHas('plan', fn ($q) => $q->where('device_type', $plan->device_type))
                    ->orderByDesc('end_at')->lockForUpdate()->get();
                $shared = app(SharedSubscriptionAccess::class);
                foreach ($candidates as $candidate) {
                    if ($candidate->isp_access === null && DB::table('n_subscription_grants')
                        ->where('subscription_id', $candidate->id)->where('kind', 'isp')->exists()) {
                        $shared->capture($candidate);
                    }
                }
                $subscription = $candidates->first(fn ($candidate) => $candidate->independentView()->isActive())
                    ?? $candidates->first(fn ($candidate) => $candidate->independentEndAt()?->gt(now()))
                    ?? $candidates->first()
                    ?? ($ownedId ? \App\Models\New\Subscription::lockForUpdate()->find($ownedId) : null);
                if (! $subscription) {
                    $subscription = new \App\Models\New\Subscription([
                        'user_id' => $user->uid, 'plan_id' => $planId, 'start_at' => today(),
                        'end_at' => $customer->expires_at->copy()->endOfDay(), 'is_active' => false, 'expiry_mode' => null,
                    ]);
                    $subscription->forceFill(['isp_access' => ['independent' => [], 'benefits' => []]])->saveQuietly();
                } else {
                    $shared->capture($subscription);
                }
                foreach ($candidates as $candidate) {
                    $shared->absorbIspOnlyRow($subscription, $candidate);
                }
                $state = $subscription->isp_access;
                $previousBenefit = $state['benefits'][$customer->id] ?? null;
                $benefit = ['plan_id' => $planId, 'start_at' => $previousBenefit
                        && \Carbon\Carbon::parse($previousBenefit['end_at'])->isSameDay($customer->expires_at)
                        ? $previousBenefit['start_at'] : today()->toDateTimeString(),
                    'end_at' => $customer->expires_at->copy()->endOfDay()->toDateTimeString(), 'is_active' => true];
                $state['benefits'][$customer->id] = $benefit;
                $subscription->forceFill(['isp_access' => $state])->saveQuietly();
                if (! $previousBenefit || $previousBenefit['end_at'] !== $benefit['end_at']) {
                    $shared->recordBenefit($subscription, $customer->id, $benefit);
                }
                $shared->reconcile($subscription);
                $subscriptions[] = $subscription->fresh('plan');
            }
            return ['user_id' => $user->uid, 'user_created' => $userCreated, 'subscriptions' => $subscriptions];
        }, 3);
    }
}
