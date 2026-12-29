@extends('isp.layouts.admin')
@section('title', 'Partner sharing')
@section('eyebrow', 'Bandwidth partners and sub-branches')
@section('content')
<div class="page-actions"><div><h2>Service sharing and settlements</h2><p>Service value records what B owes A. It does not confirm money collected from customers.</p></div></div>
<form method="GET" class="form-card partner-filters">
    <label>Sub-branch<select name="branch_id"><option value="">Choose branch</option>@foreach($branches as $option)<option value="{{ $option->id }}" @selected($branch?->id === $option->id)>{{ $option->parentBranch?->name }} → {{ $option->name }}</option>@endforeach</select></label>
    <label>Service starts in month<input type="month" name="month" value="{{ $month }}" required></label>
    <label>Find customer<input name="search" value="{{ request('search') }}" maxlength="100" placeholder="Name or username"></label>
    <button class="button secondary">Show</button>
</form>
@if($branch)
<section class="form-card partner-section">
    <h3>{{ $branch->parentBranch?->name }} (A) → {{ $branch->name }} (B)</h3>
    <p>Current sharing: A {{ number_format($branch->parent_share_percentage, 2) }}% / B {{ number_format(100 - $branch->parent_share_percentage, 2) }}%. B collects customer money and settles A's share.</p>
    <p><strong>{{ $branch->accessBlocked() ? 'Branch internet blocked' : 'No branch access block' }}</strong> · {{ $branch->access_suspended ? 'B is manually suspended.' : 'B has no manual branch suspension.' }} Customer expiry and individual suspension also apply.</p>
    <div class="partner-summary">
        <div><small>All-time A share</small><strong>₹{{ number_format($totals['parent'], 2) }}</strong></div>
        <div><small>Confirmed settlements</small><strong>₹{{ number_format($totals['confirmed'], 2) }}</strong></div>
        <div><small>Balance owed to A</small><strong>₹{{ number_format($totals['balance'], 2) }}</strong></div>
        <div><small>Pending confirmation</small><strong>₹{{ number_format($totals['pending'], 2) }}</strong></div>
    </div>
    @if($canManage)
    <form method="POST" action="{{ route('isp.partners.branch-access', $branch) }}" class="partner-inline" data-confirm="Change access for every customer in this sub-branch?">
        @csrf<input type="hidden" name="access_suspended" value="{{ $branch->access_suspended ? 0 : 1 }}">
        <label>Reason<input name="reason" required maxlength="500"></label>
        <button class="button secondary">{{ $branch->access_suspended ? 'Restore B branch access' : 'Suspend B branch access' }}</button>
    </form>
    @endif
</section>

<section class="form-card partner-section">
    <h3>Customers and service renewal</h3>
    <p>Renewal adds 30 days and records the selected package's full value once. Early renewals start after the current expiry; a different package can be selected once the current service expires. Manual suspension remains until restored.</p>
    <div class="table-wrap"><table><thead><tr><th>Customer</th><th>Package</th><th>Status / expiry</th><th>Actions</th></tr></thead><tbody>
    @forelse($customers as $customer)
    <tr>
        <td>{{ $customer->name }}<br><small>{{ $customer->username }}</small></td>
        <td>{{ $customer->package?->name }}</td>
        <td>{{ ucfirst($customer->status) }}{{ $customer->expires_at?->lt(today()) ? ' · Expired' : '' }}<br>{{ $customer->expires_at?->format('d M Y') ?? 'No expiry' }}</td>
        <td>
            @if($canSubmit)
            <form method="POST" action="{{ route('isp.partners.renew', $customer) }}" class="partner-inline" data-confirm="Renew for 30 days and record this package value in A/B sharing?">
                @csrf<input type="hidden" name="request_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                <label>Renewal package<select name="package_id" required>@foreach($packages as $package)<option value="{{ $package->id }}" @selected($customer->package_id === $package->id)>{{ $package->name }} · ₹{{ number_format($package->price, 2) }}</option>@endforeach</select></label>
                <button class="button secondary">Renew 30 days</button>
            </form>
            @endif
            @if($canManage)
            <form method="POST" action="{{ route('isp.partners.customer-access', $customer) }}" class="partner-inline">
                @csrf<input type="hidden" name="status" value="{{ $customer->status === 'active' ? 'suspended' : 'active' }}">
                <label>Reason<input name="reason" required maxlength="500"></label><button class="button secondary">{{ $customer->status === 'active' ? 'Suspend customer' : 'Restore customer' }}</button>
            </form>
            @endif
        </td>
    </tr>
    @empty<tr><td colspan="4">No customers found. Create customers through the Customers page.</td></tr>@endforelse
    </tbody></table></div>
    {{ $customers->links('isp.partials.pagination') }}
</section>

<section class="form-card partner-section">
    <h3>Service periods starting in {{ $month }}</h3>
    <p>Service value ₹{{ number_format($monthly->service_value, 2) }} · A share ₹{{ number_format($monthly->parent_share, 2) }} · B share ₹{{ number_format($monthly->branch_share, 2) }}. Each period keeps its original price and percentage.</p>
    <div class="table-wrap"><table><thead><tr><th>Customer / package</th><th>Service period</th><th>Service value</th><th>A share</th><th>B share</th><th>Recorded</th></tr></thead><tbody>
    @forelse($periods as $period)
    <tr><td>{{ $period->customer_name }} · {{ $period->username }}<br>{{ $period->package_name }}</td><td>{{ $period->starts_on->format('d M Y') }} – {{ $period->ends_on->format('d M Y') }}</td><td>₹{{ number_format($period->service_value, 2) }}</td><td>₹{{ number_format($period->parent_share, 2) }} ({{ $period->parent_percentage }}%)</td><td>₹{{ number_format($period->branch_share, 2) }}</td><td>{{ $period->created_at->format('d M Y H:i') }}</td></tr>
    @empty<tr><td colspan="6">No service periods start in this month.</td></tr>@endforelse
    </tbody></table></div>
    {{ $periods->links('isp.partials.pagination') }}
</section>

<section class="form-card partner-section">
    <h3>B → A settlements</h3>
    <p>Pending submissions do not reduce the balance. Confirmed amounts settle the oldest outstanding service shares first. Sharing debt does not automatically block internet.</p>
    @if($canSubmit)
    <form method="POST" action="{{ route('isp.partners.settlements.submit', $branch) }}" class="partner-inline">
        @csrf<label>Amount paid to A (₹)<input name="amount" type="number" min="0.01" max="{{ max(0, $totals['balance'] - $totals['pending']) }}" step="0.01" required></label>
        <label>Payment reference<input name="reference" required maxlength="255" placeholder="Unique bank / cash receipt reference"></label>
        <button class="button primary">Submit settlement</button>
    </form>
    @endif
    <div class="table-wrap"><table><thead><tr><th>Submitted</th><th>Reference</th><th>Amount</th><th>Status</th><th>Review</th></tr></thead><tbody>
    @forelse($settlements as $settlement)
    <tr><td>{{ $settlement->created_at->format('d M Y H:i') }}</td><td>{{ $settlement->reference }}</td><td>₹{{ number_format($settlement->amount, 2) }}</td><td>{{ ucfirst($settlement->status) }}</td><td>
        @if($canManage && $settlement->status === 'pending')
        <form method="POST" action="{{ route('isp.partners.settlements.review', $settlement) }}" class="partner-inline" data-confirm="Save this settlement review?">
            @csrf<label>Decision<select name="status"><option value="confirmed">Confirm money received</option><option value="rejected">Reject</option></select></label>
            <label>Review note (required to reject)<input name="review_note" maxlength="500"></label><button class="button secondary">Save review</button>
        </form>
        @else{{ $settlement->review_note }}<br>{{ $settlement->reviewed_at?->format('d M Y H:i') }}@endif
    </td></tr>
    @empty<tr><td colspan="5">No settlements submitted.</td></tr>@endforelse
    </tbody></table></div>
    {{ $settlements->links('isp.partials.pagination') }}
</section>

<section class="form-card partner-section">
    <h3>Recent activity</h3>
    <div class="table-wrap"><table><thead><tr><th>Time</th><th>Panel user</th><th>Action</th><th>Details</th></tr></thead><tbody>
    @forelse($audits as $audit)<tr><td>{{ $audit->created_at->format('d M Y H:i') }}</td><td>{{ $audit->actor_name ?? 'System' }}</td><td>{{ ucfirst(str_replace('_', ' ', $audit->action)) }}</td><td class="partner-audit-details">{{ $audit->description() }}</td></tr>@empty<tr><td colspan="4">No partner activity yet.</td></tr>@endforelse
    </tbody></table></div>
</section>
@else
<section class="form-card"><p>No sub-branches configured. An administrator can add one through Branches, choosing “Sub-branch — partner sharing” and its Bandwidth Only parent.</p></section>
@endif
@endsection
