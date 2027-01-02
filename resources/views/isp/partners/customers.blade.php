<section class="partner-panel">
    <header class="partner-panel-head"><div><span class="partner-eyebrow">CUSTOMER DIRECTORY</span><h3>Customers & service renewal</h3><p>Renewal records one 30-day period. Renewal activates a new period from today.</p></div><span class="partner-count">{{ $customers->total() }} {{ Str::plural('customer', $customers->total()) }}</span></header>
    <form method="GET" action="{{ route('isp.partners.index') }}" class="partner-search-bar">
        <input type="hidden" name="branch_id" value="{{ $branch->id }}"><input type="hidden" name="month" value="{{ $month }}"><input type="hidden" name="view" value="customers">
        <label class="partner-field"><span>Find a customer</span><input name="search" value="{{ request('search') }}" maxlength="100" placeholder="Search name or PPPoE username"></label><button class="button secondary">Search</button>@if(request()->filled('search'))<a class="partner-text-link" href="{{ $tabUrl('customers') }}">Clear search</a>@endif
    </form>
    <div class="partner-customer-list">
    @forelse($customers as $customer)
        @php($expired = $customer->expires_at?->lt(today()) ?? false)
        <article class="partner-customer-row">
            <div class="partner-customer-name"><span class="partner-avatar sub">{{ mb_strtoupper(mb_substr($customer->name, 0, 1)) }}</span><div><strong>{{ $customer->name }}</strong><small>{{ $customer->username }}</small></div></div>
            <div class="partner-customer-plan"><small>CURRENT PACKAGE</small><strong>{{ $customer->package?->name ?? 'No package assigned' }}</strong><span>{{ $customer->expires_at ? 'Valid through '.$customer->expires_at->format('d M Y') : 'No expiry set' }}</span></div>
            <span class="partner-badge {{ $expired ? 'warning' : ($customer->status === 'active' ? 'success' : 'neutral') }}"><i></i>{{ $expired ? 'Expired' : ucfirst($customer->status) }}</span>
            <div class="partner-customer-actions">
                @if($canSubmit)
                <details class="partner-row-action"><summary>Renew service <span aria-hidden="true">⌄</span></summary><div class="partner-action-drawer"><h4>Renew for 30 days</h4><p>The new period starts today, including early renewals. Choose a different package once the current period expires.</p>
                    <form method="POST" action="{{ route('isp.partners.renew', $customer) }}" data-confirm="Renew {{ $customer->name }} for 30 days and record the package value in A/B sharing?" class="partner-form-stack">
                        @csrf<input type="hidden" name="request_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                        <label class="partner-field"><span>Renewal package</span><select name="package_id" required><option value="">Choose a package</option>@foreach($packages as $package)<option value="{{ $package->id }}" @selected($customer->package_id === $package->id) @disabled(!$expired && $customer->package_id !== $package->id)>{{ $package->name }} · ₹{{ number_format($package->price, 2) }}</option>@endforeach</select></label><label class="partner-field"><span>Expiry date (optional)</span><input type="date" name="expires_at" min="{{ today()->toDateString() }}"><small>Leave blank for 30 days from today.</small></label>
                        @if(app(\App\Isp\Services\ZoStreamSubscriptionService::class)->phoneWarning($customer))<p class="alert warning">No valid customer phone. You can continue; Zo Stream Mobile/TV will not activate.</p>@endif
                        <button class="button primary" @disabled($packages->isEmpty())>Confirm renewal</button>
                    </form>
                </div></details>
                @endif
                @if($canManage)
                <details class="partner-row-action"><summary>Access control <span aria-hidden="true">⌄</span></summary><div class="partner-action-drawer"><h4>{{ $customer->status === 'active' ? 'Suspend customer' : 'Restore customer' }}</h4><p>Parent invoice blocks, branch suspension and plan expiry continue to apply.</p>
                    <form method="POST" action="{{ route('isp.partners.customer-access', $customer) }}" class="partner-form-stack">
                        @csrf<input type="hidden" name="status" value="{{ $customer->status === 'active' ? 'suspended' : 'active' }}"><label class="partner-field"><span>Reason</span><input name="reason" required maxlength="500" placeholder="Explain this access change"></label><button class="button {{ $customer->status === 'active' ? 'partner-danger-button' : 'primary' }}">{{ $customer->status === 'active' ? 'Suspend customer' : 'Restore customer' }}</button>
                    </form>
                </div></details>
                @endif
            </div>
        </article>
    @empty
        <div class="partner-empty compact"><span aria-hidden="true">♙</span><h3>{{ request()->filled('search') ? 'No matching customers' : 'No customers yet' }}</h3><p>{{ request()->filled('search') ? 'Try another name or username, or clear your search.' : 'Add customers to this sub-branch from the Customers page.' }}</p></div>
    @endforelse
    </div>
    {{ $customers->onEachSide(1)->links('isp.partials.pagination') }}
</section>
