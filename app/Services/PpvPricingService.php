<?php

namespace App\Services;

use App\Models\MovieModel;
use App\Models\New\Episode;
use App\Models\New\PlanFeature;
use App\Models\New\Season;
use App\Models\New\Subscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class PpvPricingService
{
    public function assertValidShareSettings(array $settings, ?Model $existing = null): void
    {
        $enabled = array_key_exists('ppv_share_enabled', $settings)
            ? filter_var($settings['ppv_share_enabled'], FILTER_VALIDATE_BOOLEAN)
            : (bool) ($existing?->ppv_share_enabled ?? false);
        if (! $enabled) {
            return;
        }

        $zoPercent = array_key_exists('ppv_zostream_share_percent', $settings)
            ? $settings['ppv_zostream_share_percent']
            : $existing?->ppv_zostream_share_percent;
        $ownerPercent = array_key_exists('ppv_owner_share_percent', $settings)
            ? $settings['ppv_owner_share_percent']
            : $existing?->ppv_owner_share_percent;

        if (! is_numeric($zoPercent) || ! is_numeric($ownerPercent)
            || abs((float) $zoPercent + (float) $ownerPercent - 100.0) > 0.01) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'ppv_share_enabled' => 'Zo Stream and content owner share percentages must total 100%.',
            ]);
        }
    }

    public function discountForSubscription(
        ?string $subscriptionId,
        ?string $userId,
        bool $requireOwnerMatch = true
    ): float {
        if (! $subscriptionId) {
            return 0.0;
        }

        $subscription = Subscription::with('plan')->find($subscriptionId);
        if (
            ! $subscription
            || ! $subscription->isActive()
            || ! $subscription->plan
            || ($requireOwnerMatch && (
                ! $userId
                || ! hash_equals((string) $subscription->user_id, $userId)
            ))
        ) {
            return 0.0;
        }

        return max($this->discountsForPlans([(int) $subscription->plan_id]) ?: [0.0]);
    }

    /** Return the submitted price only when it matches a price this user may pay. */
    public function validatePurchaseAmount(string $userId, string $contentId, $submittedAmount): ?float
    {
        return $this->quoteForPurchase($userId, $contentId, $submittedAmount)['amount'] ?? null;
    }

    public function quoteForPurchase(string $userId, string $contentId, $submittedAmount): ?array
    {
        $item = $this->publishedPpvItem($contentId);
        if (! $item || ! is_numeric($submittedAmount)) {
            return null;
        }

        $baseAmount = $this->baseAmount($item);
        $allowedAmounts = [$this->totalFor($item, $this->discountedAmount($baseAmount, 0.0))];
        $planIds = Subscription::query()
            ->where('user_id', $userId)
            ->currentlyActive()
            ->pluck('plan_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        foreach ($this->discountsForPlans($planIds) as $discountPercent) {
            $allowedAmounts[] = $this->totalFor($item, $this->discountedAmount($baseAmount, $discountPercent));
        }

        $submitted = round((float) $submittedAmount, 2);
        foreach (array_unique($allowedAmounts) as $allowed) {
            if (abs($submitted - $allowed) < 0.005) {
                $type = $item instanceof MovieModel ? 'movie' : ($item instanceof Episode ? 'episode' : 'season');
                return ['amount' => $allowed, 'pricing_snapshot' => app(PpvPurchasePricing::class)->fromItem($item, $type, $allowed, 'INR')];
            }
        }

        return null;
    }

    public function priceBreakdown(Model $item, float $discountedBaseAmount, ?float $originalBaseAmount = null): array
    {
        $base = round(max($discountedBaseAmount, 0), 2);
        $originalBase = round(max($originalBaseAmount ?? $discountedBaseAmount, 0), 2);
        $subscriptionDiscount = round(max($originalBase - $base, 0), 2);
        $gst = (bool) ($item->ppv_gst_enabled ?? false) ? round((float) ($item->ppv_gst_amount ?? 0), 2) : 0.0;
        $platformFee = (bool) ($item->ppv_platform_fee_enabled ?? false) ? round((float) ($item->ppv_platform_fee_amount ?? 0), 2) : 0.0;
        $shareEnabled = (bool) ($item->ppv_share_enabled ?? false);
        $zoPercent = $shareEnabled ? min(100, max(0, (float) ($item->ppv_zostream_share_percent ?? 0))) : 0.0;
        $ownerPercent = $shareEnabled ? min(100, max(0, (float) ($item->ppv_owner_share_percent ?? 0))) : 0.0;
        $totalCollected = round($base + $gst + $platformFee, 2);
        $shareBasis = $originalBase;
        $ownerShare = round($shareBasis * $ownerPercent / 100, 2);
        $zoGrossShare = $shareEnabled ? round($shareBasis - $ownerShare, 2) : 0.0;

        return [
            'base_amount' => $base,
            'original_base_amount' => $originalBase,
            'discounted_base_amount' => $base,
            'subscription_discount_amount' => $subscriptionDiscount,
            'gst_enabled' => (bool) ($item->ppv_gst_enabled ?? false),
            'gst_amount' => $gst,
            'gst_percent' => $base > 0 ? round(($gst / $base) * 100, 2) : 0.0,
            'platform_fee_enabled' => (bool) ($item->ppv_platform_fee_enabled ?? false),
            'platform_fee_amount' => $platformFee,
            'total_collect_amount' => $totalCollected,
            'shareable_collected_amount' => round($totalCollected - $gst - $platformFee, 2),
            'share_enabled' => $shareEnabled,
            'zostream_share_percent' => $zoPercent,
            'zostream_gross_share_amount' => $zoGrossShare,
            'zostream_share_amount' => $shareEnabled ? round($zoGrossShare - $subscriptionDiscount, 2) : 0.0,
            'content_owner_share_percent' => $ownerPercent,
            'content_owner_share_amount' => $ownerShare,
            'share_basis_amount' => $shareBasis,
        ];
    }

    private function totalFor(Model $item, float $discountedBase): float
    {
        return (float) $this->priceBreakdown($item, $discountedBase)['total_collect_amount'];
    }

    private function baseAmount(Model $item): float
    {
        return max(0.0, (float) ($item instanceof MovieModel ? $item->ppv_amount : $item->amount));
    }

    private function publishedPpvItem(string $contentId): ?Model
    {
        $movie = MovieModel::query()
            ->where('id', $contentId)
            ->where('status', 'Published')
            ->where('isEnable', 1)
            ->where('isPayPerView', 1)
            ->first();
        if ($movie) {
            return $movie;
        }

        $episode = Episode::query()
            ->where('id', $contentId)
            ->where('status', 'Published')
            ->where('is_active', true)
            ->where('isPayPerView', true)
            ->first();
        if ($episode) {
            return $episode;
        }

        $season = Season::query()
            ->with('movie')
            ->where('id', $contentId)
            ->where('status', 'Published')
            ->where('isPayPerView', true)
            ->first();
        if (
            $season
            && $season->movie
            && $season->movie->status === 'Published'
            && (bool) $season->movie->isEnable
        ) {
            return $season;
        }

        return null;
    }

    private function discountsForPlans(array $planIds): array
    {
        if (
            $planIds === []
            || ! Schema::hasColumn('n_plan_features', 'plan_id')
            || ! Schema::hasColumn('n_plan_features', 'ppv_discount')
        ) {
            return [];
        }

        return PlanFeature::query()
            ->whereIn('plan_id', $planIds)
            ->where('is_active', 1)
            ->pluck('ppv_discount')
            ->filter(fn ($discount) => is_numeric($discount))
            ->map(fn ($discount) => min(100.0, max(0.0, (float) $discount)))
            ->unique()
            ->values()
            ->all();
    }

    private function discountedAmount(float $amount, float $discountPercent): float
    {
        return round(max($amount - ($amount * $discountPercent / 100), 0), 2);
    }
}
