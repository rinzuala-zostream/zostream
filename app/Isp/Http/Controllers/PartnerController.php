<?php

namespace App\Isp\Http\Controllers;

use App\Isp\Models\Branch;
use App\Isp\Models\Customer;
use App\Isp\Models\Package;
use App\Isp\Models\PartnerAudit;
use App\Isp\Models\PartnerSettlement;
use App\Isp\Models\ServicePeriod;
use App\Isp\Services\BandwidthBillingService;
use App\Isp\Services\PartnerSharingService;
use App\Isp\Services\RadiusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class PartnerController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $user->branch?->isBandwidthOnly() || $user->branch?->isSubBranch(), 403);
        $request->validate(['branch_id' => ['nullable', 'integer'], 'month' => ['nullable', 'date_format:Y-m'],
            'search' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', Rule::in(['overview', 'customers', 'periods', 'settlements', 'activity'])],
            'settlement_status' => ['nullable', Rule::in(['pending', 'confirmed', 'rejected'])]]);
        $activeView = $request->input('view') ?: ($request->filled('search') ? 'customers' : 'overview');
        $branches = Branch::where('billing_type', 'sub_branch')->with('parentBranch')
            ->when(! $user->isAdmin(), fn ($query) => $user->branch?->isSubBranch()
                ? $query->whereKey($user->branch_id) : $query->where('parent_branch_id', $user->branch_id))
            ->orderBy('name')->get();
        $branch = $request->filled('branch_id') ? $branches->firstWhere('id', $request->integer('branch_id')) : $branches->first();
        abort_if($request->filled('branch_id') && ! $branch, 403);
        $branchId = $branch?->id ?? 0;
        $periods = ServicePeriod::where('branch_id', $branchId);
        $settlements = PartnerSettlement::where('branch_id', $branchId);
        $total = (float) (clone $periods)->sum('parent_share');
        $confirmed = (float) (clone $settlements)->where('status', 'confirmed')->sum('amount');
        $pending = (float) (clone $settlements)->where('status', 'pending')->sum('amount');
        $pendingCount = (clone $settlements)->where('status', 'pending')->count();
        $month = $request->input('month') ?: today()->format('Y-m');
        $report = (clone $periods)->whereBetween('starts_on', [$month.'-01', \Carbon\Carbon::createFromFormat('!Y-m', $month)->endOfMonth()->toDateString()]);
        $customerQuery = Customer::where('branch_id', $branchId);
        $customerStats = [
            'total' => (clone $customerQuery)->count(),
            'valid' => (clone $customerQuery)->where('status', 'active')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()))->count(),
            'expired' => (clone $customerQuery)->whereDate('expires_at', '<', today())->count(),
        ];
        $accessReasons = [];
        if ($branch?->access_suspended) {
            $accessReasons[] = 'Sub-branch access manually suspended';
        }
        if ($branch && ! $branch->parentBranch?->isBandwidthOnly()) {
            $accessReasons[] = 'Parent partner configuration needs attention';
        }
        if ($branch?->parentBranch?->hasOverdueBandwidthInvoice()) {
            $accessReasons[] = 'Parent bandwidth invoice overdue';
        }
        if ($branch?->parentBranch?->access_suspended) {
            $accessReasons[] = 'Parent branch access suspended';
        }

        return view('isp.partners.index', [
            'branches' => $branches, 'branch' => $branch, 'month' => $month, 'activeView' => $activeView,
            'customerStats' => $customerStats, 'pendingCount' => $pendingCount, 'accessReasons' => $accessReasons,
            'canManage' => $branch && ($user->isAdmin() || (int) $user->branch_id === (int) $branch->parent_branch_id),
            'canSubmit' => $branch && ($user->isAdmin() || (int) $user->branch_id === $branch->id),
            'totals' => ['parent' => $total, 'confirmed' => $confirmed, 'pending' => $pending, 'balance' => round($total - $confirmed, 2)],
            'monthly' => (clone $report)->selectRaw('COALESCE(SUM(service_value),0) as service_value, COALESCE(SUM(parent_share),0) as parent_share, COALESCE(SUM(branch_share),0) as branch_share')->first(),
            'periods' => $report->orderByDesc('id')->paginate(15, ['*'], 'periods_page')->withQueryString(),
            'settlements' => $settlements
                ->when($request->filled('settlement_status'), fn ($query) => $query->where('status', $request->input('settlement_status')))
                ->orderByDesc('id')->paginate(15, ['*'], 'settlements_page')->withQueryString(),
            'customers' => Customer::with('package')->where('branch_id', $branchId)
                ->when($request->filled('search'), fn ($query) => $query->where(fn ($query) => $query
                    ->where('name', 'like', '%'.$request->input('search').'%')->orWhere('username', 'like', '%'.$request->input('search').'%')))
                ->orderBy('name')->paginate(15, ['*'], 'customers_page')->withQueryString(),
            'packages' => Package::where('is_active', true)
                ->when($branch && $branch->packages()->exists(), fn ($query) => $query->whereHas('branches', fn ($query) => $query->whereKey($branchId)))
                ->orderBy('name')->get(),
            'audits' => PartnerAudit::where('branch_id', $branchId)->orderByDesc('id')->limit(30)->get(),
        ]);
    }

    public function renew(Request $request, Customer $customer, PartnerSharingService $sharing, RadiusService $radius): RedirectResponse
    {
        $this->authorizeBranch($request, $customer->branch);
        // A can inspect/suspend downstream customers; B or admin issues service periods.
        abort_unless($request->user()->isAdmin() || (int) $request->user()->branch_id === (int) $customer->branch_id, 403);
        $data = $request->validate(['package_id' => ['required', 'integer', 'exists:packages,id'], 'request_key' => ['required', 'uuid'], 'expires_at' => ['nullable', 'date', 'after_or_equal:today']]);
        $customer = $sharing->renew($customer, Package::findOrFail($data['package_id']), $data['request_key'], $request->user()->id, $data['expires_at'] ?? null);

        return $this->syncCustomer($customer, $radius, 'Service renewed; partner sharing recorded.');
    }

    public function customerAccess(Request $request, Customer $customer, RadiusService $radius): RedirectResponse
    {
        $this->authorizeBranch($request, $customer->branch, manage: true);
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'suspended'])], 'reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $customer, $data): void {
            $locked = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->authorizeBranch($request, $locked->branch, manage: true);
            if ($data['status'] === 'active' && ($locked->status !== 'active' || $locked->expires_at?->lt(today()))) {
                $locked = app(PartnerSharingService::class)->renew($locked, $locked->package, (string) \Illuminate\Support\Str::uuid(), $request->user()->id);
            } elseif ($data['status'] === 'suspended') {
                $locked->update(['status' => 'suspended']);
            }
            $this->audit($request, $locked->branch, 'parent_customer_access', ['customer_id' => $locked->id] + $data);
        });

        return $this->syncCustomer($customer->fresh(), $radius, 'Customer access setting saved. Invoice blocks and expiry still apply.');
    }

    public function branchAccess(Request $request, Branch $branch, BandwidthBillingService $billing): RedirectResponse
    {
        $this->authorizeBranch($request, $branch, manage: true);
        $data = $request->validate(['access_suspended' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $branch, $data): void {
            $locked = Branch::lockForUpdate()->findOrFail($branch->id);
            $this->authorizeBranch($request, $locked, manage: true);
            $locked->update(['access_suspended' => $data['access_suspended']]);
            $this->audit($request, $locked, 'branch_access_updated', $data);
        });
        $failed = $billing->reconcile($branch->fresh(), force: true);

        return back()->with($failed ? 'warning' : 'success', $failed
            ? 'Access setting saved. Some router updates failed; scheduled billing will retry.'
            : 'Branch access setting saved. Upstream invoice blocks and customer expiry still apply.');
    }

    public function submit(Request $request, Branch $branch): RedirectResponse
    {
        $this->authorizeBranch($request, $branch);
        abort_unless($request->user()->isAdmin() || (int) $request->user()->branch_id === $branch->id, 403);
        $data = $request->validate(['amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'reference' => ['required', 'string', 'max:255']]);
        DB::transaction(function () use ($request, $branch, $data): void {
            $locked = Branch::lockForUpdate()->findOrFail($branch->id);
            $existing = PartnerSettlement::where('branch_id', $locked->id)->where('reference', $data['reference'])->first();
            if ($existing) {
                abort_unless((int) round((float) $existing->amount * 100) === (int) round((float) $data['amount'] * 100), 422, 'Reference already used with another amount.');

                return;
            }
            $this->ensureAvailable($locked, (float) $data['amount'], includePending: true);
            $settlement = PartnerSettlement::create($data + ['branch_id' => $locked->id,
                'parent_branch_id' => $locked->parent_branch_id, 'submitted_by' => $request->user()->id]);
            $this->audit($request, $locked, 'settlement_submitted', ['settlement_id' => $settlement->id] + $data);
        });

        return back()->with('success', 'Settlement submitted. The balance changes after A confirms receipt.');
    }

    public function review(Request $request, PartnerSettlement $settlement): RedirectResponse
    {
        $branch = Branch::findOrFail($settlement->branch_id);
        $this->authorizeBranch($request, $branch, manage: true);
        $data = $request->validate(['status' => ['required', Rule::in(['confirmed', 'rejected'])],
            'review_note' => ['required_if:status,rejected', 'nullable', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $branch, $settlement, $data): void {
            $lockedBranch = Branch::lockForUpdate()->findOrFail($branch->id);
            $locked = PartnerSettlement::lockForUpdate()->findOrFail($settlement->id);
            if ($locked->status !== 'pending') {
                abort_unless($locked->status === $data['status'], 422, 'This settlement has already been reviewed.');

                return;
            }
            if ($data['status'] === 'confirmed') {
                $this->ensureAvailable($lockedBranch, (float) $locked->amount);
                $remaining = (int) round((float) $locked->amount * 100);
                foreach (ServicePeriod::where('branch_id', $branch->id)->orderBy('id')->cursor() as $period) {
                    $paid = DB::table('isp_partner_settlement_allocations')->where('service_period_id', $period->id)->sum('amount');
                    $available = (int) round(((float) $period->parent_share - (float) $paid) * 100);
                    $amount = min($remaining, $available);
                    if ($amount > 0) {
                        DB::table('isp_partner_settlement_allocations')->insert(['settlement_id' => $locked->id, 'service_period_id' => $period->id, 'amount' => $amount / 100]);
                        $remaining -= $amount;
                    }
                    if ($remaining === 0) {
                        break;
                    }
                }
                abort_if($remaining !== 0, 422, 'Settlement could not be allocated to service periods.');
            }
            $locked->update($data + ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            $this->audit($request, $lockedBranch, 'settlement_'.$data['status'], ['settlement_id' => $locked->id] + $data);
        });

        return back()->with('success', 'Settlement '.$data['status'].'.');
    }

    private function authorizeBranch(Request $request, ?Branch $branch, bool $manage = false): void
    {
        abort_unless($branch?->isSubBranch(), 404);
        $user = $request->user();
        abort_unless($user->isAdmin() || ($user->isBranchOperator() && $user->branch_id &&
            ((int) $user->branch_id === (int) $branch->parent_branch_id
                || (! $manage && (int) $user->branch_id === $branch->id))), 403);
    }

    private function ensureAvailable(Branch $branch, float $amount, bool $includePending = false): void
    {
        $due = (float) ServicePeriod::where('branch_id', $branch->id)->sum('parent_share');
        $used = (float) PartnerSettlement::where('branch_id', $branch->id)
            ->whereIn('status', $includePending ? ['confirmed', 'pending'] : ['confirmed'])->sum('amount');
        abort_if((int) round($amount * 100) > (int) round(($due - $used) * 100), 422, 'Amount exceeds the available sharing balance.');
    }

    private function audit(Request $request, Branch $branch, string $action, array $details): void
    {
        PartnerAudit::create(['branch_id' => $branch->id, 'actor_id' => $request->user()->id, 'action' => $action, 'details' => $details]);
    }

    private function syncCustomer(Customer $customer, RadiusService $radius, string $message): RedirectResponse
    {
        try {
            $radius->syncCustomer($customer);
        } catch (Throwable $e) {
            report($e);
            DB::table('customers')->where('id', $customer->id)->update(['bandwidth_access_blocked' => null]);

            return back()->with('warning', $message.' RADIUS sync failed; scheduled bandwidth billing will retry.');
        }

        return back()->with($customer->zoStreamWarning ? 'warning' : 'success',
            $message.($customer->zoStreamWarning ? ' '.$customer->zoStreamWarning : ''));
    }
}
