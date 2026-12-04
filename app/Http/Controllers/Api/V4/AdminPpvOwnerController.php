<?php

namespace App\Http\Controllers\Api\V4;

use App\Http\Controllers\Controller;
use App\Services\PpvOwnerLedger;
use App\Services\PpvOwnerSettlements;
use App\Services\PpvPurchasePricing;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminPpvOwnerController extends Controller
{
    public function __construct(private PpvOwnerLedger $ledger, private PpvOwnerSettlements $settlements) {}

    private function period(Request $request): array
    {
        return $request->validate([
            'start' => 'required|date_format:Y-m-d',
            'end' => 'required|date_format:Y-m-d|after_or_equal:start',
            'group' => 'sometimes|in:weekly,monthly',
        ]);
    }

    public function index(Request $request, string $type, string $id)
    {
        $data = $this->period($request);

        return $this->ledger->locked($type, $id, function ($scope) use ($data) {
            $this->settlements->refresh($scope);

            return response()->json(['data' => $this->settlements->enrich($scope, $this->ledger->report($scope, $data['start'], $data['end'], $data['group'] ?? 'monthly'))]);
        });
    }

    public function storePayment(Request $request, string $type, string $id)
    {
        $data = [...$this->period($request), ...$request->validate([
            'request_id' => 'required|uuid', 'owner_name' => 'required|string|max:255',
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:'.now(PpvOwnerLedger::TIMEZONE)->toDateString(),
            'currency' => 'required|regex:/^[A-Z]{3}$/',
            'amount' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/D'],
            'method' => 'required|in:bank,upi,cash,other',
            'reference' => 'nullable|string|max:255', 'note' => 'nullable|string|max:2000',
        ])];
        $amount = $this->ledger->cents($data['amount']);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Payment must be greater than zero.']);
        }

        return $this->ledger->locked($type, $id, function ($scope) use ($request, $data, $amount) {
            $hash = $this->fingerprint($scope, $data);
            $existing = DB::table('ppv_owner_payments')->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This request was already used for different payment details.');

                return response()->json(['data' => ['id' => $existing->id]]);
            }
            $this->settlements->refresh($scope);
            $rows = $this->ledger->between($this->ledger->earnings($scope), $data['start'], $data['end'])->where('currency', $data['currency']);
            $this->ledger->assertReviewed($rows);
            $balance = (int) $rows->sum('due') - (int) $rows->sum('paid');
            if ($amount > $balance) {
                throw ValidationException::withMessages(['amount' => 'Payment exceeds the outstanding owner share for this period and currency.']);
            }

            return $this->writePayment($request, $data, $amount, $rows, $hash);
        });
    }

    public function storeInvoice(Request $request, string $type, string $id)
    {
        $data = [...$this->period($request), ...$request->validate([
            'request_id' => 'required|uuid', 'owner_name' => 'required|string|max:255',
        ])];

        return $this->ledger->locked($type, $id, function ($scope) use ($request, $data) {
            $hash = $this->fingerprint($scope, $data);
            $existing = DB::table('ppv_owner_invoices')->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This request was already used for another invoice.');

                return response()->json(['data' => ['id' => $existing->id, 'number' => $existing->number]]);
            }
            $this->settlements->refresh($scope);
            $this->ledger->assertReviewed($this->ledger->between($this->ledger->earnings($scope), $data['start'], $data['end']));
            $report = $this->ledger->report($scope, $data['start'], $data['end'], $data['group'] ?? 'monthly');
            $invoice = $this->settlements->issueInvoice($scope, $data['start'], $data['end'], $data['owner_name'],
                $data['request_id'], $hash, (string) $request->input('auth_user_id'), $report,
                $this->ledger->between($this->ledger->earnings($scope), $data['start'], $data['end'])->count());

            return response()->json(['data' => $invoice], 201);
        });
    }

    public function configure(Request $request, string $type, string $id)
    {
        $data = $request->validate([
            'cadence' => 'required|in:weekly,monthly', 'owner_name' => 'required|string|max:255',
        ]);

        return $this->ledger->locked($type, $id, function ($scope) use ($request, $data) {
            $this->settlements->configure($scope, $data, (string) $request->input('auth_user_id'));

            return response()->json(['data' => $this->settlements->schedule($scope)]);
        });
    }

    public function markPaid(Request $request, string $type, string $id)
    {
        $data = $request->validate([
            'request_id' => 'required|uuid', 'mode' => 'required|in:period,all',
            'period_id' => 'required_if:mode,period|uuid', 'owner_name' => 'required_if:mode,all|string|max:255',
            'currency' => 'required|regex:/^[A-Z]{3}$/', 'expected_balance_cents' => 'required|integer|min:1|max:999999999999999',
            'paid_on' => 'sometimes|date_format:Y-m-d|before_or_equal:'.now(PpvOwnerLedger::TIMEZONE)->toDateString(),
        ]);

        return $this->ledger->locked($type, $id, function ($scope) use ($request, $data) {
            $hash = $this->fingerprint($scope, $data);
            $existing = DB::table('ppv_owner_payments')->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This request was already used for another payment.');

                return response()->json(['data' => ['id' => $existing->id]]);
            }
            abort_unless($this->settlements->schedule($scope), 422, 'Set the weekly or monthly settlement schedule first.');
            $this->settlements->refresh($scope);
            $payable = $this->settlements->payableRows($scope, $data);
            $payment = [...$data, 'owner_name' => $payable['owner_name'], 'start' => $payable['start'], 'end' => $payable['end'],
                'paid_on' => $data['paid_on'] ?? now(PpvOwnerLedger::TIMEZONE)->toDateString(), 'method' => 'other',
                'note' => $data['mode'] === 'all' ? 'Marked all outstanding settlement periods as paid.' : 'Marked settlement period as paid.'];

            return $this->writePayment($request, $payment, $payable['amount'], $payable['rows'], $hash);
        });
    }

    public function reviewPricing(Request $request, string $type, string $id, int $earningId)
    {
        $money = ['required', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/D'];
        $data = $request->validate(['request_id' => 'required|uuid', 'base_amount' => $money,
            'owner_share_percent' => ['required', 'numeric', 'between:0,100', 'regex:/^\d{1,3}(?:\.\d{1,2})?$/D'],
            'gst_amount' => $money, 'platform_fee_amount' => $money, 'note' => 'required|string|max:2000']);

        return $this->ledger->locked($type, $id, function ($scope) use ($request, $data, $earningId) {
            $hash = $this->fingerprint($scope, [...$data, 'earning_id' => $earningId]);
            $existing = DB::table('ppv_owner_pricing_reviews')->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This request was already used for another pricing review.');

                return response()->json(['data' => ['id' => $existing->id]]);
            }
            $this->ledger->sync($scope);
            $row = $this->ledger->earnings($scope)->firstWhere('id', $earningId);
            abort_unless($row, 404);
            abort_unless($row->eligible && $row->excluded_reason === null && $row->review_reason !== null, 409, 'This purchase does not need a historical pricing review.');
            abort_if($row->review_reason === 'ambiguous_transaction', 409, 'Correct the missing payment gateway before reviewing this transaction.');
            $previous = json_decode($row->pricing, true);
            $pricing = app(PpvPurchasePricing::class)->make($row->content_type, (int) $row->content_num, $row->currency,
                $this->ledger->cents($data['base_amount']), $this->ledger->cents($data['owner_share_percent']),
                $this->ledger->cents($data['gst_amount']), $this->ledger->cents($data['platform_fee_amount']),
                $previous['collected_cents'], true, 'historical_review');
            $reviewId = DB::table('ppv_owner_pricing_reviews')->insertGetId([
                'earning_id' => $row->id, 'request_id' => $data['request_id'], 'request_hash' => $hash,
                'before' => $row->pricing, 'after' => json_encode($pricing, JSON_THROW_ON_ERROR),
                'note' => $data['note'], 'created_by' => (string) $request->input('auth_user_id'), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ppv_owner_earnings')->where('id', $row->id)->update(['pricing' => json_encode($pricing, JSON_THROW_ON_ERROR),
                'amount_cents' => $pricing['owner_cents'], 'snapshot_version' => 1, 'review_reason' => null, 'updated_at' => now()]);
            $this->settlements->refresh($scope);

            return response()->json(['data' => ['id' => $reviewId]], 201);
        });
    }

    private function writePayment(Request $request, array $data, int $amount, Collection $rows, string $hash)
    {
        $paymentId = (string) Str::uuid();
        DB::table('ppv_owner_payments')->insert([
            'id' => $paymentId, 'request_id' => $data['request_id'], 'request_hash' => $hash,
            'owner_name' => $data['owner_name'], 'period_start' => $data['start'], 'period_end' => $data['end'],
            'paid_on' => $data['paid_on'], 'currency' => $data['currency'], 'amount_cents' => $amount,
            'method' => $data['method'], 'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null,
            'created_by' => (string) $request->input('auth_user_id'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $remaining = $amount;
        // Allocate oldest unpaid sales first, so overlapping weekly/monthly views agree.
        foreach ($rows as $row) {
            $take = min($remaining, max(0, $row->due - $row->paid));
            if ($take > 0) {
                DB::table('ppv_owner_allocations')->insert(['payment_id' => $paymentId, 'earning_id' => $row->id, 'amount_cents' => $take]);
                $remaining -= $take;
            }
            if ($remaining === 0) {
                break;
            }
        }
        abort_unless($remaining === 0, 409, 'The balance changed. Reload the statement.');

        return response()->json(['data' => ['id' => $paymentId]], 201);
    }

    public function invoice(string $invoiceId)
    {
        $invoice = DB::table('ppv_owner_invoices')->where('id', $invoiceId)->first();
        abort_unless($invoice, 404);

        $snapshot = json_decode($invoice->snapshot, true);
        $live = null;
        try {
            $live = $this->ledger->lockedKey($snapshot['scope_key'], function ($scope) use ($snapshot) {
                $this->ledger->sync($scope);

                return $this->ledger->statement($this->ledger->earnings($scope), $snapshot['start'], $snapshot['end']);
            });
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            // An issued invoice remains downloadable if its content has been deleted.
        }

        return Pdf::loadView('ppv-owner-invoice', ['number' => $invoice->number, 'statement' => $snapshot, 'live' => $live,
            'payments' => $live ? $live['payments']->map(fn ($p) => (array) $p)->all() : $snapshot['payments']])
            ->setPaper('a4')->download($invoice->number.'.pdf');
    }

    private function fingerprint(array $scope, array $data): string
    {
        unset($data['request_id'], $data['group']);
        ksort($data);

        return hash('sha256', $scope['type'].':'.$scope['item']->num.'|'.json_encode($data, JSON_THROW_ON_ERROR));
    }
}
