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
use Illuminate\Validation\ValidationException;

class PpvOwnerLedger
{
    public const TIMEZONE = 'Asia/Kolkata';

    /** All arithmetic after parsing money uses integer minor units. */
    public function cents(string|int|float $value): int
    {
        $value = (string) $value;
        if (! preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $value)) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive amount with at most two decimal places.']);
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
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

    /** Snapshot each source payment once; viewing another period cannot recreate earnings. */
    public function sync(array $scope): void
    {
        foreach ($scope['targets'] as ['type' => $type, 'item' => $item]) {
            $aliases = $this->aliases($type, $item);
            $base = $type === 'movie' ? $item->ppv_amount : $item->amount;
            $pricing = app(PpvPricingService::class)->priceBreakdown($item, (float) $base);
            $basis = $this->cents(number_format($pricing['share_basis_amount'], 2, '.', ''));
            $percent = $this->cents(number_format($pricing['content_owner_share_percent'], 2, '.', ''));
            $ownerCents = intdiv($basis * $percent + 5000, 10000);
            foreach (['current' => 'n_payment_histories', 'legacy' => 'ppv_payment'] as $source => $table) {
                $query = DB::table($table)->whereIn('movie_id', $aliases);
                if ($source === 'current') {
                    $query->where('app_payment_type', 'ppv');
                }
                $hasCurrency = Schema::hasColumn($table, 'currency');
                $query->orderBy('id')->chunkById(500, function ($rows) use ($type, $item, $pricing, $ownerCents, $source, $hasCurrency) {
                    $existing = DB::table('ppv_owner_earnings')->where('source', $source)
                        ->whereIn('source_id', $rows->pluck('id'))->get()->keyBy('source_id');
                    $inserts = [];
                    $eligibilityChanges = [0 => [], 1 => []];
                    foreach ($rows as $row) {
                        $status = strtolower(trim((string) ($source === 'current' ? $row->status : $row->payment_status)));
                        $eligible = in_array($status, $source === 'current' ? ['success'] : ['success', 'captured', 'completed'], true);
                        if (isset($existing[$row->id])) {
                            // Refunds remove earnings, but never erase a payment that was already made.
                            if ((bool) $existing[$row->id]->eligible !== $eligible) {
                                $eligibilityChanges[(int) $eligible][] = $existing[$row->id]->id;
                            }

                            continue;
                        }
                        if (! $eligible || ! $item->isPayPerView || ! $pricing['share_enabled']) {
                            continue;
                        }
                        $date = ($source === 'current' ? $row->payment_date : $row->purchase_date) ?: $row->created_at;
                        $inserts[] = [
                            'source' => $source, 'source_id' => $row->id,
                            'content_type' => $type, 'content_num' => $item->num,
                            'earned_on' => $date ? CarbonImmutable::parse($date, config('app.timezone'))->setTimezone(self::TIMEZONE)->toDateString() : null,
                            'currency' => $hasCurrency ? (strtoupper(trim((string) $row->currency)) ?: 'INR') : 'INR',
                            'amount_cents' => $ownerCents, 'eligible' => true,
                            'pricing' => json_encode($pricing, JSON_THROW_ON_ERROR),
                            'created_at' => now(), 'updated_at' => now(),
                        ];
                    }
                    foreach ($eligibilityChanges as $eligible => $ids) {
                        if ($ids) {
                            DB::table('ppv_owner_earnings')->whereIn('id', $ids)->update(['eligible' => (bool) $eligible, 'updated_at' => now()]);
                        }
                    }
                    if ($inserts) {
                        DB::table('ppv_owner_earnings')->insertOrIgnore($inserts);
                    }
                });
            }
        }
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
            $row->due = $row->eligible ? (int) $row->amount_cents : 0;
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

            return ['currency' => $currency, 'earned_cents' => $due, 'paid_cents' => $paid,
                'balance_cents' => $due - $paid,
                'status' => $paid > $due ? 'Credit' : ($due === $paid ? 'Paid' : ($paid ? 'Partially paid' : 'Unpaid'))];
        })->values()->all();
    }

    public function statement(Collection $all, string $start, string $end): array
    {
        $selected = $this->between($all, $start, $end);
        $allocations = DB::table('ppv_owner_allocations')->whereIn('earning_id', $selected->pluck('id'))
            ->selectRaw('payment_id, SUM(amount_cents) as allocated_cents')->groupBy('payment_id')->get()->keyBy('payment_id');
        $payments = DB::table('ppv_owner_payments')->whereIn('id', $allocations->keys())->orderByDesc('paid_on')->get()
            ->map(function ($row) use ($allocations) {
                $row->allocated_cents = (int) $allocations[$row->id]->allocated_cents;
                unset($row->request_hash, $row->request_id);

                return $row;
            });

        return ['totals' => $this->totals($selected), 'payments' => $payments, 'sales_count' => $selected->count()];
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
            'undated_count' => $all->whereNull('earned_on')->count(),
            'share_configured' => $scope['targets']->filter(fn ($t) => $t['item']->isPayPerView)->every(fn ($t) => (bool) $t['item']->ppv_share_enabled),
        ];
    }
}
