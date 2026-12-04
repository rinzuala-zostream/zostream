<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PpvOwnerSettlements
{
    public function __construct(private PpvOwnerLedger $ledger) {}

    public function key(array $scope): string
    {
        return $scope['type'].':'.$scope['item']->num;
    }

    public function schedule(array $scope): ?object
    {
        return DB::table('ppv_owner_schedules')->where('scope_key', $this->key($scope))->first();
    }

    /** Call while holding the ledger's shared parent lock. Catch up after scheduler downtime. */
    public function refresh(array $scope): void
    {
        $this->ledger->sync($scope);
        $schedule = $this->schedule($scope);
        if (! $schedule) {
            return;
        }
        $today = CarbonImmutable::now(PpvOwnerLedger::TIMEZONE)->startOfDay();
        $next = CarbonImmutable::parse($schedule->next_start, PpvOwnerLedger::TIMEZONE);
        while ($next->lte($today)) {
            $end = $schedule->cadence === 'weekly' ? $next->endOfWeek() : $next->endOfMonth();
            DB::table('ppv_owner_periods')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'scope_key' => $schedule->scope_key,
                'cadence' => $schedule->cadence, 'owner_name' => $schedule->owner_name,
                'starts_on' => $next->toDateString(), 'ends_on' => $end->toDateString(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $next = $end->addDay()->startOfDay();
        }
        DB::table('ppv_owner_schedules')->where('scope_key', $schedule->scope_key)->update(['next_start' => $next->toDateString()]);
        $rows = $this->ledger->earnings($scope);
        $open = DB::table('ppv_owner_periods')->where('scope_key', $schedule->scope_key)->whereNull('closed_at')
            ->where('ends_on', '<', $today->toDateString())->orderBy('starts_on')->get();
        foreach ($open as $period) {
            $report = $this->ledger->statement($rows, $period->starts_on, $period->ends_on);
            $invoice = $this->issueInvoice($scope, $period->starts_on, $period->ends_on, $period->owner_name,
                $period->id, hash('sha256', 'scheduled:'.$period->id), 'scheduler', $report,
                $report['sales_count']);
            DB::table('ppv_owner_periods')->where('id', $period->id)->update([
                'closed_at' => now(), 'invoice_id' => $invoice['id'], 'updated_at' => now(),
            ]);
        }
    }

    public function configure(array $scope, array $data, string $actor): void
    {
        $this->refresh($scope);
        $existing = $this->schedule($scope);
        $today = CarbonImmutable::now(PpvOwnerLedger::TIMEZONE);
        if ($existing) {
            if (isset($data['starts_on']) && $data['starts_on'] !== $existing->starts_on) {
                throw ValidationException::withMessages(['starts_on' => 'The first period is already recorded. Schedule changes apply after the current period ends.']);
            }
            DB::table('ppv_owner_schedules')->where('scope_key', $existing->scope_key)->update([
                'cadence' => $data['cadence'], 'owner_name' => trim($data['owner_name']), 'updated_at' => now(),
            ]);
        } else {
            $firstSale = $this->ledger->earnings($scope)->whereNotNull('earned_on')->min('earned_on');
            $start = CarbonImmutable::parse($data['starts_on'] ?? $firstSale ?? $today->toDateString(), PpvOwnerLedger::TIMEZONE);
            $start = $data['cadence'] === 'weekly' ? $start->startOfWeek() : $start->startOfMonth();
            DB::table('ppv_owner_schedules')->insert([
                'scope_key' => $this->key($scope), 'cadence' => $data['cadence'], 'owner_name' => trim($data['owner_name']),
                'starts_on' => $start->toDateString(), 'next_start' => $start->toDateString(),
                'created_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->refresh($scope);
    }

    public function periods(array $scope, ?Collection $earnings = null): Collection
    {
        $earnings ??= $this->ledger->earnings($scope);

        return DB::table('ppv_owner_periods as p')->leftJoin('ppv_owner_invoices as i', 'i.id', '=', 'p.invoice_id')
            ->where('p.scope_key', $this->key($scope))->orderByDesc('p.starts_on')
            ->get(['p.*', 'i.number as invoice_number', 'i.snapshot as invoice_snapshot'])
            ->map(function ($p) use ($earnings) {
                $p->totals = $this->ledger->totals($this->ledger->between($earnings, $p->starts_on, $p->ends_on));
                $p->invoice_totals = $p->invoice_snapshot ? json_decode($p->invoice_snapshot, true)['totals'] : [];
                unset($p->invoice_snapshot);
                // A generated record is never marked paid merely because its amount is zero.
                $totals = collect($p->totals);
                $p->status = 'Unpaid';
                if ($totals->contains(fn ($t) => $t['balance_cents'] < 0)) {
                    $p->status = 'Credit';
                } elseif ($totals->isNotEmpty() && $totals->every(fn ($t) => $t['balance_cents'] === 0) && $totals->sum('paid_cents') > 0) {
                    $p->status = 'Paid';
                } elseif ($totals->contains(fn ($t) => $t['paid_cents'] > 0)) {
                    $p->status = 'Partially paid';
                }
                $p->totals = $totals->map(fn ($t) => $t['earned_cents'] === 0 && $t['paid_cents'] === 0 ? [...$t, 'status' => 'Unpaid'] : $t)->all();

                return $p;
            });
    }

    public function enrich(array $scope, array $report): array
    {
        $earnings = $this->ledger->earnings($scope);
        $periods = $this->periods($scope, $earnings);
        $outstanding = collect();
        foreach ($periods->whereNotNull('closed_at')->groupBy('owner_name') as $owner => $ownerPeriods) {
            $rows = $earnings->filter(fn ($r) => $ownerPeriods->contains(fn ($p) => $r->earned_on !== null && $r->earned_on >= $p->starts_on && $r->earned_on <= $p->ends_on));
            foreach ($this->ledger->totals($rows) as $total) {
                $outstanding->push([...$total, 'owner_name' => (string) $owner]);
            }
        }

        return [...$report, 'schedule' => $this->schedule($scope), 'settlements' => $periods,
            'closed_outstanding' => $outstanding,
            'first_earned_on' => $earnings->whereNotNull('earned_on')->min('earned_on')];
    }

    public function payableRows(array $scope, array $data): array
    {
        $earnings = $this->ledger->earnings($scope);
        $periods = DB::table('ppv_owner_periods')->where('scope_key', $this->key($scope))->whereNotNull('closed_at')->get();
        if ($data['mode'] === 'period') {
            $periods = $periods->where('id', $data['period_id']);
        } else {
            $periods = $periods->where('owner_name', $data['owner_name']);
        }
        abort_if($periods->isEmpty(), 422, 'There are no completed settlement periods to pay.');
        $owners = $periods->pluck('owner_name')->unique();
        abort_unless($owners->count() === 1, 422, 'Pay each content owner separately.');
        $rows = $earnings->where('currency', $data['currency'])->filter(fn ($r) => $periods->contains(fn ($p) => $r->earned_on !== null && $r->earned_on >= $p->starts_on && $r->earned_on <= $p->ends_on));
        // Do not silently offset an older refund against a different unpaid invoice.
        abort_if($rows->contains(fn ($r) => $r->due < $r->paid), 409, 'A refund credit needs reconciliation before these periods can be marked paid.');
        $amount = (int) $rows->sum('due') - (int) $rows->sum('paid');
        abort_unless($amount > 0, 409, 'These periods are already paid. Refresh the balances.');
        abort_unless($amount === (int) $data['expected_balance_cents'], 409, 'The outstanding balance changed. Refresh before marking paid.');

        return ['rows' => $rows, 'amount' => $amount, 'owner_name' => $owners->first(),
            'start' => $periods->min('starts_on'), 'end' => $periods->max('ends_on')];
    }

    public function issueInvoice(array $scope, string $start, string $end, string $owner, string $requestId,
        string $hash, string $actor, array $report, int $salesCount): array
    {
        $existing = DB::table('ppv_owner_invoices')->where('request_id', $requestId)->first();
        if ($existing) {
            abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This request was already used for another invoice.');

            return ['id' => $existing->id, 'number' => $existing->number];
        }
        $id = (string) Str::uuid();
        $number = 'PPV-'.now(PpvOwnerLedger::TIMEZONE)->format('Ymd').'-'.strtoupper(str_replace('-', '', $id));
        $snapshot = ['scope_key' => $this->key($scope), 'content_title' => $scope['item']->title,
            'owner_name' => $owner, 'start' => $start, 'end' => $end, 'totals' => $report['totals'],
            'payments' => $report['payments']->all(), 'issued_at' => now(PpvOwnerLedger::TIMEZONE)->toIso8601String(), 'sales_count' => $salesCount];
        DB::table('ppv_owner_invoices')->insert(['id' => $id, 'number' => $number, 'scope_key' => $this->key($scope),
            'request_id' => $requestId, 'request_hash' => $hash, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'created_by' => $actor, 'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id, 'number' => $number];
    }
}
