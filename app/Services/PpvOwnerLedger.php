<?php

namespace App\Services;

use App\Models\MovieModel;
use App\Models\New\Episode;
use App\Models\New\Season;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PpvOwnerLedger
{
    public const TIMEZONE = 'Asia/Kolkata';

    /** All arithmetic after parsing money uses integer minor units. */
    public function cents(string|int|float $value): int
    {
        return PpvPurchasePricing::cents($value);
    }

    public function scope(string $type, string $id, bool $byNumber = false): array
    {
        $class = match ($type) {
            'movie', 'parent' => MovieModel::class,
            'season' => Season::class,
            'episode' => Episode::class,
            default => abort(404),
        };
        $item = $class::where($byNumber ? 'num' : 'id', $id)->first();
        if (! $item && ctype_digit($id)) {
            $item = $class::where('num', $id)->first();
        }
        abort_unless($item, 404);
        $root = match ($type) {
            'movie', 'parent' => $item,
            'season' => $item->movie,
            'episode' => $item->season?->movie,
        };
        abort_unless($root, 422, 'This content must have a parent movie before recording owner payments.');
        $targets = collect();
        if ($type === 'parent') {
            $item->loadMissing('seasons.episodes.season');
            $targets->push(['type' => 'movie', 'item' => $item]);
            foreach ($item->seasons as $season) {
                $targets->push(['type' => 'season', 'item' => $season]);
                foreach ($season->episodes as $episode) {
                    $targets->push(['type' => 'episode', 'item' => $episode]);
                }
            }
        } else {
            $targets->push(['type' => $type, 'item' => $item]);
        }

        return ['type' => $type, 'item' => $item, 'root' => $root, 'targets' => $targets];
    }

    public function locked(string $type, string $id, Closure $action, bool $byNumber = false): mixed
    {
        // Resolve before starting the transaction. On MySQL REPEATABLE READ,
        // a consistent read before waiting for the lock would retain stale balances.
        $rootNum = $this->scope($type, $id, $byNumber)['root']->num;

        return DB::transaction(function () use ($type, $id, $rootNum, $action, $byNumber) {
            // Parent, movie, season and episode payments all serialize on this row.
            MovieModel::where('num', $rootNum)->lockForUpdate()->firstOrFail();
            $scope = $this->scope($type, $id, $byNumber);
            abort_unless((string) $scope['root']->num === (string) $rootNum, 409, 'Content moved to another parent. Reload the statement.');

            return $action($scope);
        }, 3);
    }

    public function lockedKey(string $key, Closure $action): mixed
    {
        [$type, $num] = explode(':', $key, 2);

        return $this->locked($type, $num, $action, true);
    }

    private function aliases(string $type, Model $item): array
    {
        return array_values(array_unique(array_filter([
            (string) $item->id,
            $type === 'movie' ? (string) $item->num : null,
            $type === 'episode' && $item->season ? $item->season->movie_id.'_'.$item->id : null,
        ], fn ($id) => $id !== null && $id !== '')));
    }

    private function decode(mixed $value): array
    {
        $decoded = is_array($value) ? $value : json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** Use captured prices first, then freeze the established legacy calculation on first import. */
    public function sync(array $scope): void
    {
        $columns = [];
        foreach (['current' => 'n_payment_histories', 'legacy' => 'ppv_payment'] as $source => $table) {
            $columns[$source] = Schema::getColumnListing($table);
        }
        foreach ($scope['targets'] as ['type' => $type, 'item' => $item]) {
            $records = collect();
            foreach (['current' => 'n_payment_histories', 'legacy' => 'ppv_payment'] as $source => $table) {
                $query = DB::table($table)->whereIn('movie_id', $this->aliases($type, $item));
                if ($source === 'current') {
                    $query->where('app_payment_type', 'ppv');
                }
                $wanted = ['id', 'user_id', 'movie_id', 'created_at', 'currency', 'meta', 'ppv_pricing_snapshot',
                    ...($source === 'current' ? ['amount', 'status', 'payment_date', 'transaction_id', 'payment_gateway'] : ['amount_paid', 'payment_status', 'purchase_date', 'payment_id', 'pg'])];
                foreach ($query->select(array_values(array_intersect($wanted, $columns[$source])))->orderBy('id')->get() as $row) {
                    $ref = trim((string) ($source === 'current' ? ($row->transaction_id ?? '') : ($row->payment_id ?? '')));
                    if (in_array(strtolower($ref), ['', 'manual', 'null', 'none', '0', 'n/a'], true)) {
                        $ref = '';
                    }
                    $gateway = strtolower(trim((string) ($source === 'current' ? ($row->payment_gateway ?? '') : ($row->pg ?? ''))));
                    $gateway = match ($gateway) {
                        'phone pe', 'phone_pe' => 'phonepe', 'razor pay' => 'razorpay', default => $gateway
                    };
                    $status = strtolower(trim((string) ($source === 'current' ? $row->status : $row->payment_status)));
                    $meta = $this->decode($row->meta ?? null);
                    $free = $gateway === 'admin_grant' || filter_var($meta['category_grant'] ?? false, FILTER_VALIDATE_BOOLEAN);
                    $date = ($source === 'current' ? ($row->payment_date ?? null) : ($row->purchase_date ?? null)) ?: ($row->created_at ?? null);
                    $amount = $this->cents($source === 'current' ? $row->amount : $row->amount_paid);
                    $records->push(['source' => $source, 'source_id' => $row->id, 'key' => $source.':'.$row->id,
                        'identity' => $ref !== '' ? hash('sha256', json_encode([(string) $row->user_id, $type, (int) $item->num, $ref])) : $source.':'.$row->id,
                        'reference' => $ref, 'gateway' => $gateway, 'status' => $status, 'free' => $free,
                        'successful' => in_array($status, $source === 'current' ? ['success'] : ['success', 'captured', 'completed'], true),
                        'refunded' => in_array($status, ['refund', 'refunded'], true),
                        'date' => $date ? CarbonImmutable::parse($date, config('app.timezone'))->setTimezone(self::TIMEZONE)->toDateString() : null,
                        'currency' => strtoupper(trim((string) ($row->currency ?? 'INR'))) ?: 'INR', 'collected' => $amount,
                        'snapshot' => $this->decode($row->ppv_pricing_snapshot ?? null)]);
                }
            }
            $existing = DB::table('ppv_owner_earnings')->where('content_type', $type)->where('content_num', $item->num)->get()->keyBy(fn ($r) => $r->source.':'.$r->source_id);
            $paid = DB::table('ppv_owner_allocations')->whereIn('earning_id', $existing->pluck('id'))
                ->selectRaw('earning_id, SUM(amount_cents) AS paid')->groupBy('earning_id')->pluck('paid', 'earning_id');
            foreach ($records->groupBy('identity') as $identity => $sameReference) {
                $gateways = $sameReference->pluck('gateway')->filter()->unique();
                // Unknown gateways can join a single known provider, but must not merge two known providers.
                $groups = $gateways->count() > 1 ? $sameReference->groupBy('gateway') : collect([$sameReference]);
                foreach ($groups as $gateway => $rows) {
                    $key = hash('sha256', $identity.':'.($gateways->count() > 1 ? $gateway : 'shared'));
                    $this->syncTransaction($type, $item, $rows, $existing, $paid, $key, $gateways->count() > 1 && $gateway === '');
                }
            }
        }
    }

    private function syncTransaction(string $type, Model $item, Collection $rows, Collection $existing, Collection $paid, string $identity, bool $ambiguous): void
    {
        $active = $rows->contains('successful', true) && ! $rows->contains('refunded', true);
        if (! $active && ! $rows->contains(fn ($r) => isset($existing[$r['key']]))) {
            return;
        }
        $ranked = $rows->sortBy(fn ($r) => [isset($existing[$r['key']]) && (int) ($paid[$existing[$r['key']]->id] ?? 0) > 0 ? 0 : 1, $r['successful'] ? 0 : 1, $r['source'] === 'current' ? 0 : 1, $r['source_id']])->values();
        $canonical = $ranked->first();
        $pricingService = app(PpvPurchasePricing::class);
        $pricing = null;
        $candidates = collect();
        foreach ($ranked as $r) {
            $candidates->push($this->decode(($existing[$r['key']] ?? null)?->pricing));
            $candidates->push($r['snapshot']);
        }
        foreach ($candidates->sortBy(fn ($p) => match ($p['origin'] ?? '') {
            'historical_review' => 0, 'checkout' => 1, 'legacy_ledger' => 2, 'legacy_catalog' => 3, default => 4
        }) as $candidate) {
            if ($pricingService->valid($candidate, $type, (int) $item->num, $canonical['currency'], $canonical['collected'])) {
                $pricing = $candidate;
                break;
            }
        }
        if (! $pricing && ! $canonical['free']) {
            $pricing = $pricingService->legacyBasis($item, $type, $canonical['currency'], $canonical['collected'],
                $this->decode(($existing[$canonical['key']] ?? null)?->pricing));
        }
        $verifiedPrices = $candidates->filter(fn ($p) => in_array($p['origin'] ?? '', ['checkout', 'historical_review'], true)
            && $pricingService->valid($p, $type, (int) $item->num, $canonical['currency'], $canonical['collected']));
        $priceConflict = $verifiedPrices->map(fn ($p) => json_encode([$p['base_cents'], $p['owner_percent_bps'], $p['gst_cents'], $p['platform_fee_cents'], $p['share_enabled']]))->unique()->count() > 1;
        $conflicting = $priceConflict || $rows->map(fn ($r) => $r['currency'].':'.$r['collected'])->unique()->count() > 1;
        $reviewed = ($pricing['origin'] ?? '') === 'historical_review';
        $reason = $active && ! $canonical['free'] ? (
            $ambiguous ? 'ambiguous_transaction' : ($conflicting && ! $reviewed ? 'transaction_amount_conflict' : (! $pricing ? 'pricing_unavailable' : null))
        ) : null;
        foreach ($rows as $r) {
            $duplicate = $r['key'] !== $canonical['key'];
            $old = $existing[$r['key']] ?? null;
            $oldPricing = $this->decode($old?->pricing);
            $snapshot = $pricing ?? ['version' => 0, 'currency' => $canonical['currency'], 'content_type' => $type,
                'content_num' => (int) $item->num, 'collected_cents' => $canonical['collected'], 'reference' => $canonical['reference'],
                'unverified_previous_pricing' => array_key_exists('unverified_previous_pricing', $oldPricing) ? $oldPricing['unverified_previous_pricing'] : ($oldPricing ?: null)];
            $snapshot['reference'] = $canonical['reference'];
            $snapshot['payment_state'] = $rows->contains('refunded', true) ? 'refunded' : ($active ? 'success' : 'inactive');
            $data = ['content_type' => $type, 'content_num' => $item->num,
                'earned_on' => $old?->earned_on ?? $r['date'], 'currency' => $r['currency'],
                'amount_cents' => $pricing['owner_cents'] ?? ($old?->amount_cents ?? 0),
                'eligible' => $active && ! $duplicate && ! $canonical['free'],
                'review_reason' => ! $duplicate ? $reason : null,
                'excluded_reason' => $duplicate ? 'duplicate_transaction' : ($canonical['free'] ? 'free_admin_grant' : null),
                'transaction_key' => $identity, 'snapshot_version' => $pricing ? 1 : 0,
                'pricing' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'updated_at' => now()];
            if ($old) {
                DB::table('ppv_owner_earnings')->where('id', $old->id)->update($data);
            } else {
                DB::table('ppv_owner_earnings')->insert([...$data, 'source' => $r['source'], 'source_id' => $r['source_id'], 'created_at' => now()]);
            }
        }
    }

    public function assertPayable(Collection $rows): void
    {
        abort_if($rows->contains(fn ($r) => $r->eligible && $r->review_reason !== null), 409, 'Payment data is inconsistent. Correct its recorded amount, currency or pricing before paying this period.');
    }

    public function earnings(array $scope): Collection
    {
        if ($scope['targets']->isEmpty()) {
            return collect();
        }
        $rows = DB::table('ppv_owner_earnings')->where(function ($q) use ($scope) {
            foreach ($scope['targets'] as ['type' => $type, 'item' => $item]) {
                $q->orWhere(fn ($q) => $q->where('content_type', $type)->where('content_num', $item->num));
            }
        })->orderBy('earned_on')->orderBy('id')->get();
        $allocated = DB::table('ppv_owner_allocations')->whereIn('earning_id', $rows->pluck('id'))
            ->selectRaw('earning_id, SUM(amount_cents) as paid')->groupBy('earning_id')->pluck('paid', 'earning_id');

        return $rows->map(function ($row) use ($allocated) {
            $row->due = $row->eligible && $row->review_reason === null ? (int) $row->amount_cents : 0;
            $row->paid = (int) ($allocated[$row->id] ?? 0);

            return $row;
        });
    }

    public function between(Collection $rows, string $start, string $end): Collection
    {
        return $rows->filter(fn ($r) => $r->earned_on !== null && $r->earned_on >= $start && $r->earned_on <= $end)->values();
    }

    public function totals(Collection $rows): array
    {
        return $rows->groupBy('currency')->map(function ($rows, $currency) {
            $due = (int) $rows->sum('due');
            $paid = (int) $rows->sum('paid');

            $pending = $rows->filter(fn ($r) => $r->eligible && $r->review_reason !== null)->count();
            $priced = $rows->filter(fn ($r) => $r->eligible && $r->review_reason === null && (int) $r->snapshot_version === 1);
            $snapshots = $priced->map(fn ($r) => $this->decode($r->pricing));

            return ['currency' => $currency, 'earned_cents' => $due, 'paid_cents' => $paid,
                'balance_cents' => $due - $paid, 'issue_count' => $pending, 'purchase_count' => $priced->count(),
                'legacy_pricing_count' => $snapshots->filter(fn ($p) => in_array($p['origin'] ?? '', ['legacy_ledger', 'legacy_catalog'], true))->count(),
                'collected_cents' => (int) $snapshots->sum('collected_cents'), 'gst_cents' => (int) $snapshots->sum('gst_cents'),
                'platform_fee_cents' => (int) $snapshots->sum('platform_fee_cents'),
                'zostream_gross_cents' => (int) $snapshots->sum('zostream_gross_cents'),
                'discount_cents' => (int) $snapshots->sum('discount_cents'), 'price_adjustment_cents' => (int) $snapshots->sum('price_adjustment_cents'), 'zostream_cents' => (int) $snapshots->sum('zostream_cents'),
                'status' => $pending ? 'Data issue' : ($paid > $due ? 'Credit' : ($due === $paid ? 'Paid' : ($paid ? 'Partially paid' : 'Unpaid')))];
        })->values()->all();
    }

    public function statement(Collection $all, string $start, string $end, bool $includePayments = true): array
    {
        $selected = $this->between($all, $start, $end);
        $summary = DB::table('ppv_owner_allocations as a')
            ->join('ppv_owner_payments as p', 'p.id', '=', 'a.payment_id')
            ->whereIn('a.earning_id', $selected->pluck('id'))
            ->selectRaw('COUNT(DISTINCT p.id) as payment_count, MAX(p.paid_on) as last_paid_on')->first();
        $paymentSummary = ['count' => (int) $summary->payment_count, 'last_paid_on' => $summary->last_paid_on];
        if (! $includePayments) {
            return ['totals' => $this->totals($selected), 'payment_summary' => $paymentSummary,
                'sales_count' => $selected->where('eligible', true)->count()];
        }
        $allocations = DB::table('ppv_owner_allocations')->whereIn('earning_id', $selected->pluck('id'))
            ->selectRaw('payment_id, SUM(amount_cents) as allocated_cents')->groupBy('payment_id')->get()->keyBy('payment_id');
        $payments = DB::table('ppv_owner_payments')->whereIn('id', $allocations->keys())->orderByDesc('paid_on')->get()
            ->map(function ($row) use ($allocations) {
                $row->allocated_cents = (int) $allocations[$row->id]->allocated_cents;
                unset($row->request_hash, $row->request_id);

                return $row;
            });

        return ['totals' => $this->totals($selected), 'payments' => $payments, 'payment_summary' => $paymentSummary, 'sales_count' => $selected->where('eligible', true)->count()];
    }

    public function report(array $scope, string $start, string $end, string $group): array
    {
        $all = $this->earnings($scope);
        $statement = $this->statement($all, $start, $end);
        $periods = $all->whereNotNull('earned_on')->groupBy(function ($r) use ($group) {
            $day = CarbonImmutable::parse($r->earned_on, self::TIMEZONE);

            return ($group === 'weekly' ? $day->startOfWeek() : $day->startOfMonth())->toDateString();
        })->sortKeysDesc()->map(function ($rows, $date) use ($group) {
            $day = CarbonImmutable::parse($date, self::TIMEZONE);

            return ['start' => $date, 'end' => ($group === 'weekly' ? $day->endOfWeek() : $day->endOfMonth())->toDateString(), 'totals' => $this->totals($rows)];
        })->values();
        $scopeKey = $scope['type'].':'.$scope['item']->num;
        $invoices = DB::table('ppv_owner_invoices')->where('scope_key', $scopeKey)->orderByDesc('created_at')->get(['id', 'number', 'snapshot', 'created_at'])
            ->map(function ($i) {
                $s = json_decode($i->snapshot, true);

                return ['id' => $i->id, 'number' => $i->number, 'start' => $s['start'], 'end' => $s['end'], 'owner_name' => $s['owner_name'], 'created_at' => $i->created_at];
            })->values();

        return ['start' => $start, 'end' => $end, 'timezone' => self::TIMEZONE,
            'totals' => $statement['totals'], 'all_time' => $this->totals($all),
            'periods' => $periods, 'payments' => $statement['payments'], 'invoices' => $invoices,
            'undated_count' => $all->filter(fn ($r) => $r->eligible && $r->earned_on === null)->count(),
            'data_issues' => $all->filter(fn ($r) => $r->eligible && $r->review_reason !== null)->map(function ($r) {
                $p = $this->decode($r->pricing);

                return ['id' => $r->id, 'date' => $r->earned_on, 'source' => $r->source, 'currency' => $r->currency,
                    'reason' => $r->review_reason, 'collected_cents' => $p['collected_cents'] ?? 0, 'reference' => $p['reference'] ?? ''];
            })->values(),
            'share_configured' => $scope['targets']->filter(fn ($t) => $t['item']->isPayPerView)->every(fn ($t) => (bool) $t['item']->ppv_share_enabled),
        ];
    }
}
