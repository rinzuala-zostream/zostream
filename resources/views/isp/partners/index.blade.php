@extends('isp.layouts.admin')
@section('title', 'Partner sharing')
@section('eyebrow', 'Bandwidth partners & sub-branches')
@section('content')
@php
    $partnerQuery = ['branch_id' => $branch?->id, 'month' => $month];
    $tabUrl = fn ($view) => route('isp.partners.index', $partnerQuery + ['view' => $view]);
    $reportDate = \Carbon\Carbon::createFromFormat('!Y-m', $month);
    $parentShare = min(100, max(0, (float) $branch?->parent_share_percentage));
    $availableSettlement = max(0, round($totals['balance'] - $totals['pending'], 2));
@endphp
<div class="partner-workspace">
    <section class="partner-hero">
        <div><span class="partner-eyebrow">PARTNER OPERATIONS</span><h2>A clear view of every share.</h2><p>Manage customer service, review earnings and keep settlements with your bandwidth partner in order.</p></div>
        <div class="partner-hero-note"><span aria-hidden="true">⇄</span><div><strong>{{ $branches->count() }} {{ Str::plural('sub-branch', $branches->count()) }}</strong><small>Within your account access</small></div></div>
    </section>

    <form method="GET" action="{{ route('isp.partners.index') }}" class="partner-toolbar">
        <input type="hidden" name="view" value="{{ $activeView }}">
        <label class="partner-field partner-branch-picker"><span>Partner / sub-branch</span><select name="branch_id" required aria-label="Choose partner sub-branch">
            @if($branches->isEmpty())<option value="">No sub-branches configured</option>@endif
            @foreach($branches->groupBy('parent_branch_id') as $siblings)
                <optgroup label="{{ $siblings->first()->parentBranch?->name ?? 'Parent unavailable' }}">
                    @foreach($siblings as $option)<option value="{{ $option->id }}" @selected($branch?->id === $option->id)>{{ $option->name }}</option>@endforeach
                </optgroup>
            @endforeach
        </select></label>
        <label class="partner-field"><span>Service start month</span><input type="month" name="month" value="{{ $month }}" required></label>
        <button class="button primary" @disabled(!$branch)>Apply selection <span aria-hidden="true">→</span></button>
        <small>Month filters service reports.<br>Settlement balances include all periods.</small>
    </form>

    @if($branch)
    <section class="partner-context" aria-label="Current partner relationship">
        <div class="partner-relationship">
            <div class="partner-identity"><span class="partner-avatar">A</span><div><small>PARENT BANDWIDTH PARTNER</small><strong>{{ $branch->parentBranch?->name ?? 'Parent unavailable' }}</strong></div></div>
            <span class="partner-relationship-arrow" aria-hidden="true">→</span>
            <div class="partner-identity"><span class="partner-avatar sub">B</span><div><small>SUB-BRANCH</small><strong>{{ $branch->name }}</strong></div></div>
        </div>
        <div class="partner-ratio"><div><span>A <b>{{ number_format($parentShare, 2) }}%</b></span><span>B <b>{{ number_format(100 - $parentShare, 2) }}%</b></span></div><div class="partner-ratio-track" aria-hidden="true"><span style="width: {{ $parentShare }}%"></span></div><small>Current split · full package value</small></div>
        <div class="partner-access-status"><span class="partner-badge {{ count($accessReasons) ? 'danger' : 'success' }}"><i></i>{{ count($accessReasons) ? 'Branch access blocked' : 'Branch access clear' }}</span><small>{{ count($accessReasons) ? implode(' · ', $accessReasons) : 'Individual customer expiry and suspension still apply.' }}</small></div>
    </section>

    <section class="partner-kpis" aria-label="All-time settlement summary">
        <article class="partner-kpi"><span>A SHARE ACCRUED</span><strong>₹{{ number_format($totals['parent'], 2) }}</strong><small>All recorded service periods</small></article>
        <article class="partner-kpi"><span>CONFIRMED SETTLEMENTS</span><strong>₹{{ number_format($totals['confirmed'], 2) }}</strong><small>Receipt confirmed by A</small></article>
        <article class="partner-kpi balance"><span>BALANCE OWED TO A</span><strong>₹{{ number_format($totals['balance'], 2) }}</strong><small>Accrued share less confirmed receipts</small></article>
        <article class="partner-kpi"><span>AWAITING CONFIRMATION</span><strong>₹{{ number_format($totals['pending'], 2) }}</strong><a href="{{ $tabUrl('settlements') }}">{{ $pendingCount }} pending {{ Str::plural('submission', $pendingCount) }} <span aria-hidden="true">↗</span></a></article>
    </section>

    <nav class="partner-tabs" aria-label="Partner workspace views">
        @foreach(['overview' => 'Overview', 'customers' => 'Customers', 'periods' => 'Service periods', 'settlements' => 'Settlements', 'activity' => 'Activity'] as $view => $label)
        <a href="{{ $tabUrl($view) }}" @class(['is-active' => $activeView === $view]) @if($activeView === $view) aria-current="page" @endif>{{ $label }}@if($view === 'customers')<span>{{ $customerStats['total'] }}</span>@elseif($view === 'settlements' && $pendingCount)<span class="needs-review">{{ $pendingCount }}</span>@endif</a>
        @endforeach
    </nav>

    @include('isp.partners.'.$activeView)

    @if($canManage)
    <details class="partner-branch-control">
        <summary><span><strong>Branch access control</strong><small>Suspend or restore internet for every customer in {{ $branch->name }}.</small></span><span aria-hidden="true">⌄</span></summary>
        <div class="partner-control-body">
            <p>Restoring this branch keeps upstream invoice blocks, customer expiry and individual suspension in force.</p>
            <form method="POST" action="{{ route('isp.partners.branch-access', $branch) }}" data-confirm="Change access for every customer in {{ $branch->name }}?" class="partner-action-form">
                @csrf<input type="hidden" name="access_suspended" value="{{ $branch->access_suspended ? 0 : 1 }}">
                <label class="partner-field"><span>Reason for this change</span><input name="reason" required maxlength="500" placeholder="Explain why branch access is changing"></label>
                <button class="button {{ $branch->access_suspended ? 'primary' : 'partner-danger-button' }}">{{ $branch->access_suspended ? 'Restore branch access' : 'Suspend branch access' }}</button>
            </form>
        </div>
    </details>
    @endif
    @else
    <section class="partner-empty partner-panel"><span aria-hidden="true">⇄</span><h3>Your partner workspace starts here</h3><p>No sub-branches are assigned yet. Choose a Bandwidth Only parent and configure its sub-branch to start tracking service shares.</p>@if(auth()->user()->isAdmin())<a class="button primary" href="{{ route('isp.branches.create') }}">Add a sub-branch</a>@endif</section>
    @endif
</div>
@endsection
@push('scripts')
<script>
document.querySelectorAll('[data-settlement-review]').forEach(form => {
    const decision = form.querySelector('[name="status"]');
    const note = form.querySelector('[name="review_note"]');
    const update = () => {
        note.required = decision.value === 'rejected';
        note.placeholder = note.required ? 'Explain why this settlement is rejected' : 'Optional note for this review';
    };
    decision.addEventListener('change', update);
    update();
});
</script>
@endpush
