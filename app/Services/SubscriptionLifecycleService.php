<?php

namespace App\Services;

use App\Models\New\PaymentHistory;
use App\Models\New\Plan;
use App\Models\New\Subscription;
use App\Models\UserModel;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Lock the account before payment, grant, subscription or device mutations. */
class SubscriptionLifecycleService
{
    public function lockAccount(string $userId): void
    {
        UserModel::where('uid', $userId)->lockForUpdate()->firstOrFail();
    }

    public function paymentKey(PaymentHistory $payment): string
    {
        $identity = trim((string) $payment->transaction_id);
        // Separate WiFi order lines are legitimate; other receipts identify one purchase globally.
        $line = app(InvoiceService::class)->isZoStreamWifiPayment($payment) ? ':'.$payment->plan_id : '';
        return hash('sha256', strtolower((string) $payment->payment_gateway).':'.($identity ?: 'payment:'.$payment->id).$line);
    }

    public function settle(PaymentHistory $payment): Subscription
    {
        return DB::transaction(function () use ($payment) {
            $this->lockAccount((string) $payment->user_id);
            $payment = PaymentHistory::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status === 'success') {
                return Subscription::findOrFail($payment->subscription_id);
            }
            if ($payment->status === 'refunded') {
                throw ValidationException::withMessages(['payment' => 'A refunded payment cannot be activated.']);
            }
            $plan = Plan::findOrFail($payment->plan_id);
            $wifi = app(InvoiceService::class)->isZoStreamWifiPayment($payment);
            $subscription = $this->grant((string) $payment->user_id, $plan,
                $wifi ? 'wifi' : (string) $payment->payment_gateway, $this->paymentKey($payment), [
                    'kind' => $wifi ? 'complimentary' : 'standard',
                    'days' => $wifi ? 30 : $plan->duration_days,
                    'inclusive_days' => $wifi,
                    'payment_id' => $payment->id,
                ]);
            $payment->update(['subscription_id' => $subscription->id, 'status' => 'success',
                'payment_date' => now(), 'expiry_date' => $subscription->independentView()->end_at]);
            return $subscription;
        }, 3);
    }

    /** Caller identity is a stable hashed receipt/code key, or a UUID for an intentional manual grant. */
    public function grant(string $userId, Plan $plan, string $source, string $key, array $options = []): Subscription
    {
        abort_unless(config('subscriptions.grants_enabled', true), 503, 'Subscription activation is temporarily unavailable.');
        return DB::transaction(function () use ($userId, $plan, $source, $key, $options) {
            $this->lockAccount($userId);
            $prior = DB::table('n_subscription_grants')->where('activation_key', $key)->first();
            if ($prior) {
                abort_unless((string) $prior->user_id === $userId && (int) $prior->plan_id === (int) $plan->id, 409,
                    'This activation belongs to another account or plan.');
                return Subscription::findOrFail($prior->subscription_id);
            }
            $at = now(); // Captured once for the entitlement calculation, in the existing app timezone.
            $kind = $options['kind'] ?? 'standard';
            $subscription = Subscription::where('user_id', $userId)->where('is_active', true)
                ->where('start_at', '<=', $at)
                ->whereHas('plan', fn ($q) => $q->where('device_type', $plan->device_type))
                ->where('end_at', '>=', $at->copy()->startOfDay())
                ->orderByDesc('end_at')->lockForUpdate()->first();
            $managed = $subscription?->isp_access !== null;
            $independent = $subscription?->independentView();
            $previous = $independent?->is_active ? $independent->effectiveEndAt() : null;
            $valid = $previous && $previous->gt($at);
            if (! $valid && ! $managed) $subscription = null; // Keep expired history rather than rewriting its period.
            $start = isset($options['start']) ? $options['start']->copy() : $at->copy();
            $base = $valid ? $previous->copy() : $start->copy();
            $days = $kind === 'standard' ? $plan->duration_days : ($options['days'] ?? $plan->duration_days);
            if (isset($options['end'])) {
                $end = $options['end']->copy();
            } else {
                $end = Subscription::endAtForDuration($kind === 'manual' ? $start : $base, (int) $days);
            }
            if (isset($options['end']) && $end->lte($start) && $kind !== 'provider') {
                throw ValidationException::withMessages(['end_at' => 'Expiry must be after the period start.']);
            }
            if ($kind === 'complimentary') {
                $end = $options['end'] ?? (!empty($options['inclusive_days'])
                    ? $this->inclusiveBenefitEnd($at, (int) $days) : Subscription::endAtForDuration($at, (int) $days));
                if (!empty($options['inclusive_days'])) $options['inclusive_end'] = true;
                $end = $end->copy();
            }
            // An override or benefit must never remove previously authorized access.
            if ($valid && $previous->gt($end)) {
                $end = $previous->copy();
                $options['inclusive_end'] = false;
            }
            if ($end->lte($start)) {
                throw ValidationException::withMessages(['end_at' => 'Expiry must be after the period start.']);
            }
            $values = ['plan_id' => $plan->id, 'end_at' => $end, 'is_active' => true, 'expiry_mode' => !empty($options['inclusive_end']) ? null : 'instant'];
            if ($subscription) {
                if ($managed) {
                    $subscription->forceFill($independent->accessSnapshot());
                    $subscription->unsetRelation('plan');
                }
                // Keep paid plan/quality when a complimentary benefit overlaps a paid entitlement.
                if ($kind === 'complimentary' && $valid) $values['plan_id'] = $independent->plan_id;
                if ($managed && ! $valid) $values['start_at'] = $start;
                $subscription->update($values);
            } else {
                $subscription = Subscription::create($values + ['user_id' => $userId, 'start_at' => $start]);
            }
            $this->record($subscription, $key, $source, $kind, $kind === 'standard' ? (int) $plan->duration_days : ($kind === 'bonus' || !isset($options['end']) ? (int) $days : null),
                $kind === 'complimentary' || $kind === 'manual' || $kind === 'provider' ? $start : $base,
                $previous, $options['payment_id'] ?? null, $options['reason'] ?? null, (int) $plan->id);
            return $subscription;
        }, 3);
    }

    public function record(Subscription $subscription, string $key, string $source, string $kind,
        ?int $days, Carbon $start, ?Carbon $previous, ?int $paymentId = null, ?string $reason = null, ?int $planId = null): void
    {
        DB::table('n_subscription_grants')->insert([
            'activation_key' => $key, 'user_id' => $subscription->user_id,
            'subscription_id' => $subscription->id, 'plan_id' => $planId ?? $subscription->plan_id,
            'payment_id' => $paymentId, 'device_type' => $subscription->plan->device_type,
            'source' => $source, 'kind' => $kind, 'duration_days' => $days, 'expiry_mode' => $subscription->expiry_mode,
            'grant_start' => $start, 'grant_end' => $subscription->end_at,
            'previous_expiry' => $previous, 'resulting_expiry' => $subscription->end_at,
            'reason' => $reason, 'historical_provenance' => 'unknown', 'created_at' => now(),
        ]);
        if ($kind !== 'isp' && $subscription->isp_access !== null) {
            app(\App\Isp\Services\SharedSubscriptionAccess::class)->recordIndependentAccess($subscription);
        }
    }

    /** Approved complimentary date-count policy; never use for a standard paid purchase. */
    public function inclusiveBenefitEnd(Carbon $start, int $days): Carbon
    {
        return Subscription::endAtForDuration($start, $days)->subDay()->endOfDay();
    }

    public function manualDate(string $value, bool $end = false): Carbon
    {
        $date = Carbon::parse($value)->setTimezone(config('app.timezone'));
        // Retain date-only admin form behavior, but preserve explicit provider/admin timestamps.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return $end ? $date->endOfDay() : $date->startOfDay();
        }
        return $date;
    }
}
