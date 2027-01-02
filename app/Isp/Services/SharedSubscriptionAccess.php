<?php

namespace App\Isp\Services;

use App\Models\New\Subscription;
use App\Services\SubscriptionLifecycleService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** One effective subscription, with independently revocable ISP benefits. */
class SharedSubscriptionAccess
{
    public function capture(Subscription $subscription): void
    {
        if ($subscription->isp_access !== null) {
            return;
        }
        $ispOnly = DB::table('n_subscription_grants')->where('subscription_id', $subscription->id)
            ->where('kind', 'isp')->exists()
            && ! DB::table('n_subscription_grants')->where('subscription_id', $subscription->id)
                ->where('kind', '!=', 'isp')->where('source', '!=', 'isp_complimentary')->exists();
        $benefits = [];
        if ($ispOnly) {
            $grants = DB::table('n_subscription_grants')->where('subscription_id', $subscription->id)
                ->where('kind', 'isp')->orderBy('id')->get();
            foreach ($grants as $grant) {
                if (preg_match('/^isp_customer:(\d+)$/', $grant->source, $match)) {
                    $benefits[(int) $match[1]] = ['plan_id' => $grant->plan_id, 'start_at' => $grant->grant_start,
                        'end_at' => $grant->grant_end, 'is_active' => $subscription->is_active];
                }
            }
        }
        $subscription->forceFill(['isp_access' => [
            'independent' => $ispOnly ? [] : $subscription->accessSnapshot(), 'benefits' => $benefits,
        ]])->saveQuietly();
    }

    public function reconcile(Subscription $subscription): Subscription
    {
        if ($subscription->isp_access === null) {
            return $subscription;
        }

        return DB::transaction(function () use ($subscription): Subscription {
            app(SubscriptionLifecycleService::class)->lockAccount((string) $subscription->user_id);
            $current = Subscription::lockForUpdate()->findOrFail($subscription->id);
            $state = $current->isp_access;
            $independent = $current->independentView();
            $independentActive = $independent->isActive();
            $benefits = collect($state['benefits'] ?? [])->filter(fn (array $benefit): bool => ! empty($benefit['is_active']) && Carbon::parse($benefit['start_at'])->lte(now())
                && Carbon::parse($benefit['end_at'])->copy()->startOfDay()->addDay()->gt(now()));
            $last = $benefits->sortByDesc('end_at')->first();
            $benefitEnd = $last ? Carbon::parse($last['end_at'])->startOfDay()->addDay() : null;
            $independentEnd = $independentActive ? $independent->effectiveEndAt() : null;
            if (! $independentActive && ! $last) {
                $values = ($state['independent'] ?? []) + ['is_active' => false];
                $values['is_active'] = false;
            } elseif ($independentEnd && (! $benefitEnd || $independentEnd->gte($benefitEnd))) {
                $values = $state['independent'];
            } else {
                $values = [
                    'plan_id' => $independentActive ? $independent->plan_id : $last['plan_id'],
                    'start_at' => $independentActive ? $independent->start_at : Carbon::parse($last['start_at']),
                    'end_at' => Carbon::parse($last['end_at'])->endOfDay(),
                    'expiry_mode' => null, 'is_active' => true,
                ];
            }
            $current->forceFill($values)->saveQuietly();
            $subscription->setRawAttributes($current->getAttributes(), true);
            $subscription->unsetRelation('plan');

            return $subscription;
        }, 3);
    }

    public function recordIndependentAccess(Subscription $subscription): void
    {
        if ($subscription->isp_access === null) {
            return;
        }
        $state = $subscription->isp_access;
        $state['independent'] = $subscription->accessSnapshot();
        $subscription->forceFill(['isp_access' => $state])->saveQuietly();
        $this->reconcile($subscription);
    }

    public function disableCustomer(Subscription $subscription, int $customerId): void
    {
        $this->capture($subscription);
        $state = $subscription->isp_access;
        if (isset($state['benefits'][$customerId])) {
            $state['benefits'][$customerId]['is_active'] = false;
        }
        $subscription->forceFill(['isp_access' => $state])->saveQuietly();
        $this->reconcile($subscription);
    }

    public function moveBenefitsForDeviceSwitch(Subscription $subscription, string $oldType): void
    {
        $benefits = $subscription->isp_access['benefits'] ?? [];
        if (! $benefits) {
            return;
        }
        $state = $subscription->isp_access;
        $state['benefits'] = [];
        $subscription->forceFill(['isp_access' => $state])->saveQuietly();
        $target = Subscription::activeForUserAndDeviceType($subscription->user_id, $oldType)
            ->whereKeyNot($subscription->id)->lockForUpdate()->first();
        if (! $target) {
            $first = reset($benefits);
            $target = new Subscription([
                'user_id' => $subscription->user_id, 'plan_id' => $first['plan_id'],
                'start_at' => $first['start_at'], 'end_at' => $first['end_at'],
                'expiry_mode' => null, 'is_active' => false,
            ]);
            $target->forceFill(['isp_access' => ['independent' => [], 'benefits' => []]])->saveQuietly();
        } else {
            $this->capture($target);
        }
        $targetState = $target->isp_access;
        $targetState['benefits'] = array_replace($targetState['benefits'], $benefits);
        $target->forceFill(['isp_access' => $targetState])->saveQuietly();
        foreach ($benefits as $customerId => $benefit) {
            $this->recordBenefit($target, (int) $customerId, $benefit);
        }
        $this->reconcile($target);
    }

    public function absorbIspOnlyRow(Subscription $target, Subscription $other): void
    {
        if ($other->id === $target->id || $other->isp_access === null
            || ! empty($other->isp_access['independent'])) {
            return;
        }
        $state = $target->isp_access;
        foreach ($other->isp_access['benefits'] as $customerId => $benefit) {
            if (! isset($state['benefits'][$customerId])) {
                $state['benefits'][$customerId] = $benefit;
                $this->recordBenefit($target, (int) $customerId, $benefit);
            }
        }
        $target->forceFill(['isp_access' => $state])->saveQuietly();
        $oldState = $other->isp_access;
        $oldState['benefits'] = [];
        $other->forceFill(['isp_access' => $oldState])->saveQuietly();
        $this->reconcile($other);
    }

    public function recordBenefit(Subscription $subscription, int $customerId, array $benefit): void
    {
        // Audit the ISP period, rather than the combined paid + ISP expiry.
        $audit = clone $subscription;
        $audit->forceFill($benefit);
        $audit->expiry_mode = null;
        $audit->unsetRelation('plan');
        app(SubscriptionLifecycleService::class)->record($audit,
            hash('sha256', (string) \Illuminate\Support\Str::uuid()), 'isp_customer:'.$customerId,
            'isp', null, Carbon::parse($benefit['start_at']), null, reason: 'ISP benefit synchronized');
    }
}
