<?php

namespace App\Services;

use App\Models\MovieModel;
use App\Models\New\Episode;
use App\Models\New\Season;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Server-produced money snapshots. The original base pays the owner; discounts belong to Zo Stream. */
class PpvPurchasePricing
{
    public static function cents(string|int|float $value): int
    {
        if (! preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', (string) $value)) {
            throw ValidationException::withMessages(['amount' => 'Enter a non-negative amount with at most two decimal places.']);
        }
        [$whole, $fraction] = array_pad(explode('.', (string) $value, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public function make(string $type, int $num, string $currency, int $base, int $percent, int $gst, int $fee, int $collected, bool $enabled, string $origin): array
    {
        $legacy = in_array($origin, ['legacy_ledger', 'legacy_catalog'], true);
        if ($percent > 10000 || min($base, $percent, $gst, $fee, $collected) < 0 || (! $legacy && ($collected < $gst + $fee || $collected > $base + $gst + $fee))) {
            throw ValidationException::withMessages(['base_amount' => 'The original base and fees must cover the recorded payment; owner percentage must be between 0 and 100.']);
        }
        $owner = $enabled ? intdiv($base * $percent + 5000, 10000) : 0;
        $discount = max(0, $base + $gst + $fee - $collected);
        $adjustment = max(0, $collected - $base - $gst - $fee);

        return ['version' => 1, 'origin' => $origin, 'content_type' => $type, 'content_num' => $num,
            'currency' => $currency, 'base_cents' => $base, 'owner_percent_bps' => $percent,
            'owner_cents' => $owner, 'gst_cents' => $gst, 'platform_fee_cents' => $fee,
            'collected_cents' => $collected, 'discount_cents' => $discount, 'price_adjustment_cents' => $adjustment,
            'zostream_gross_cents' => $base - $owner, 'zostream_cents' => $collected - $gst - $fee - $owner,
            'share_enabled' => $enabled, 'recorded_at' => now()->toIso8601String()];
    }

    public function capture(string $contentId, string|int|float $amount, string $currency = 'INR', ?string $typeHint = null, mixed $paymentDate = null): ?array
    {
        // The catalog base is INR. A foreign-currency base needs native store pricing or an explicit historical review.
        if ($currency !== 'INR' || ($paymentDate && CarbonImmutable::parse($paymentDate)->lt(now()->subMinutes(5)))) {
            return null;
        }
        $types = $typeHint && in_array($typeHint, ['movie', 'season', 'episode'], true) ? [$typeHint] : ['movie', 'season', 'episode'];
        foreach ($types as $type) {
            $class = ['movie' => MovieModel::class, 'season' => Season::class, 'episode' => Episode::class][$type];
            if (! Schema::hasTable((new $class)->getTable())) {
                continue;
            }
            $item = $class::where('id', $contentId)->first();
            if (! $item && $type === 'movie' && ctype_digit($contentId)) {
                $item = $class::where('num', $contentId)->first();
            }
            if (! $item && $type === 'episode' && str_contains($contentId, '_')) {
                [$parent, $episode] = explode('_', $contentId, 2);
                $item = Episode::where('id', $episode)->whereHas('season', fn ($q) => $q->where('movie_id', $parent))->first();
            }
            if (! $item) {
                continue;
            }

            return $this->fromItem($item, $type, $amount, $currency);
        }

        return null;
    }

    public function fromItem(Model $item, string $type, string|int|float $amount, string $currency): ?array
    {
        if ($currency !== 'INR') {
            return null;
        }
        try {
            app(PpvPricingService::class)->assertValidShareSettings([], $item);
            $base = self::cents(number_format((float) ($type === 'movie' ? $item->ppv_amount : $item->amount), 2, '.', ''));
            $percent = self::cents(number_format((float) ($item->ppv_owner_share_percent ?? 0), 2, '.', ''));
            $gst = $item->ppv_gst_enabled ? self::cents(number_format((float) $item->ppv_gst_amount, 2, '.', '')) : 0;
            $fee = $item->ppv_platform_fee_enabled ? self::cents(number_format((float) $item->ppv_platform_fee_amount, 2, '.', '')) : 0;

            return $this->make($type, $item->num, $currency, $base, $percent, $gst, $fee, self::cents($amount), (bool) $item->ppv_share_enabled, 'checkout');
        } catch (ValidationException) {
            return null;
        }
    }

    /** Keep the established legacy calculation without claiming it was captured at checkout. */
    public function legacyBasis(Model $item, string $type, string $currency, int $collected, array $previous): ?array
    {
        // Do not label an INR catalog price as a native foreign-currency price.
        if ($currency !== 'INR') {
            return null;
        }
        for ($depth = 0; $depth < 5 && is_array($previous['unverified_previous_pricing'] ?? null); $depth++) {
            $previous = $previous['unverified_previous_pricing'];
        }
        $savedBase = $previous['share_basis_amount'] ?? $previous['original_base_amount'] ?? null;
        $saved = is_numeric($savedBase) && isset($previous['content_owner_share_percent']);
        try {
            $base = self::cents(number_format((float) ($saved ? $savedBase : ($type === 'movie' ? $item->ppv_amount : $item->amount)), 2, '.', ''));
            $percent = self::cents(number_format((float) ($saved ? $previous['content_owner_share_percent'] : ($item->ppv_owner_share_percent ?? 0)), 2, '.', ''));
            $gst = self::cents(number_format((float) ($saved ? ($previous['gst_amount'] ?? 0) : ($item->ppv_gst_enabled ? $item->ppv_gst_amount : 0)), 2, '.', ''));
            $fee = self::cents(number_format((float) ($saved ? ($previous['platform_fee_amount'] ?? 0) : ($item->ppv_platform_fee_enabled ? $item->ppv_platform_fee_amount : 0)), 2, '.', ''));

            return $this->make($type, $item->num, $currency, $base, $percent, $gst, $fee, $collected,
                $saved ? (bool) ($previous['share_enabled'] ?? true) : (bool) $item->ppv_share_enabled,
                $saved ? 'legacy_ledger' : 'legacy_catalog');
        } catch (ValidationException) {
            return null;
        }
    }

    public function valid(?array $snapshot, string $type, int $num, string $currency, int $collected): bool
    {
        if (! $snapshot || ($snapshot['version'] ?? 0) !== 1 || ! in_array($snapshot['origin'] ?? '', ['checkout', 'historical_review', 'legacy_ledger', 'legacy_catalog'], true)
            || ($snapshot['content_type'] ?? '') !== $type || ($snapshot['content_num'] ?? 0) !== $num
            || ($snapshot['currency'] ?? '') !== $currency || ($snapshot['collected_cents'] ?? -1) !== $collected) {
            return false;
        }
        foreach (['base_cents', 'owner_percent_bps', 'gst_cents', 'platform_fee_cents', 'collected_cents'] as $key) {
            if (! isset($snapshot[$key]) || ! is_int($snapshot[$key])) {
                return false;
            }
        }
        try {
            $check = $this->make($type, $num, $currency, $snapshot['base_cents'], $snapshot['owner_percent_bps'], $snapshot['gst_cents'], $snapshot['platform_fee_cents'], $collected, (bool) ($snapshot['share_enabled'] ?? false), $snapshot['origin']);
        } catch (ValidationException) {
            return false;
        }
        foreach (['owner_cents', 'discount_cents', 'zostream_gross_cents', 'zostream_cents'] as $key) {
            if (($snapshot[$key] ?? null) !== $check[$key]) {
                return false;
            }
        }

        return ($snapshot['price_adjustment_cents'] ?? 0) === $check['price_adjustment_cents'];
    }
}
