@extends('isp.layouts.admin')
@section('title', 'Payments')
@section('eyebrow', 'Collections')
@section('content')
<section class="payment-hero">
    @if($activeView === 'collect')
        <div><span>SMART COLLECTION</span><h2>Collect, split and activate.</h2><p>Select a customer and the panel will calculate every share before payment.</p></div>
        <div class="payment-hero-badge"><i>✓</i><span><strong>Secure checkout</strong><small>Server-verified Cashfree payment</small></span></div>
    @else
        <div><span>MONTHLY REVENUE</span><h2>Track every collection.</h2><p>Review a month, compare it with the previous month and inspect every transaction.</p></div>
        <div class="payment-hero-badge"><i>↗</i><span><strong>{{ $selectedMonth->format('F Y') }}</strong><small>{{ number_format($collectionSummary->payment_count) }} completed payments</small></span></div>
    @endif
</section>

<nav class="payment-view-tabs" aria-label="Payment views">
    <a class="{{ $activeView === 'collections' ? 'active' : '' }}" href="{{ route('isp.payments.index', array_filter(['view' => 'collections', 'month' => $selectedMonth->format('Y-m'), 'router_id' => $selectedRouterId])) }}"><i>▦</i><span><strong>Payment Collections</strong><small>Monthly revenue and history</small></span></a>
    <a class="{{ $activeView === 'collect' ? 'active' : '' }}" href="{{ route('isp.payments.index', ['view' => 'collect']) }}"><i>₹</i><span><strong>Collect Payment</strong><small>Renew a customer package</small></span></a>
</nav>

@if($activeView === 'collect')
<form id="paymentForm" class="payment-workspace" method="POST" action="{{ route('isp.payments.store') }}" data-checkout-url="{{ route('isp.payments.checkout') }}" data-complete-url="{{ route('isp.payments.cashfree.complete') }}" data-ott-deduction="0" data-operator-percentage="{{ config('services.zostream_subscription.operator_percentage', 20) }}">@csrf
    <section class="payment-entry-card">
        <div class="payment-section-head"><span>01</span><div><h3>Customer & payment</h3><p>Choose the subscriber and how the payment was received.</p></div></div>
        <div class="payment-fields">
            <label class="payment-field full"><span>Customer</span><select id="paymentCustomer" name="customer_id" required><option value="">Search or choose a customer</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" data-package-id="{{ $customer->package_id }}" data-package-ids='@json($customer->branch?->packages->pluck("id")->values() ?? [])' data-phone="{{ $customer->phone }}" data-bandwidth-only="{{ $customer->branch?->isBandwidthOnly() ? '1' : '0' }}" data-branch="{{ $customer->branch?->name }}" data-operator-percentage="{{ $customer->branch?->isBandwidthOnly() ? 0 : ($customer->branch?->operator_percentage ?? config('services.zostream_subscription.operator_percentage', 20)) }}" data-ott-deduction="{{ $customer->branch?->isBandwidthOnly() ? 0 : ($customer->branch?->ott_deduction ?? 0) }}" @selected(old('customer_id', $selectedCustomer) == $customer->id)>{{ $customer->name }} · {{ $customer->username }}</option>@endforeach</select></label>
            <label class="payment-field full"><span>Package</span><select id="paymentPackage" name="package_id" required disabled><option value="">Select a customer first</option>@foreach($packages as $package)<option value="{{ $package->id }}" data-includes-zostream="{{ $package->includesZoStream() ? '1' : '0' }}" data-price="{{ $package->price }}" data-package="{{ $package->name }}">{{ $package->name }} · {{ $package->includesZoStream() ? 'With Zo Stream' : 'Internet only' }} · ₹{{ number_format($package->price, 0) }} · {{ \App\Isp\Models\Customer::ACCESS_PERIOD_DAYS }} days</option>@endforeach</select><small id="paymentPackageHelp">The customer's current package will be selected automatically.</small></label>
            <label class="payment-field full"><span>Payment method</span><select id="paymentMethod" name="method"><option value="cashfree">Cashfree checkout</option><option value="cash">Cash received</option><option value="upi">UPI received</option><option value="bank">Bank transfer received</option><option value="card">Card payment received</option></select><small>For a payment already received, select its method to record it without checkout.</small></label>
            <label class="payment-field full"><span>Notes</span><textarea name="notes" placeholder="Add an optional note for this collection">{{ old('notes') }}</textarea></label>
        </div>
        <div class="renew-card"><i>↻</i><span><strong>Automatic 30-day renewal</strong><small>Every activation or renewal starts a new 30-day period from today. The customer is activated and synced with RADIUS after successful payment.</small></span></div>
    </section>

    <aside class="payment-calculation-card">
        <div class="payment-section-head compact"><span>02</span><div><h3>Payment breakdown</h3><p>Calculated automatically.</p></div></div>
        <input id="packageAmount" type="hidden">
        <input id="ottDeduction" type="hidden">
        <input id="distributableAmount" type="hidden">
        <input id="operatorCommission" type="hidden">
        <input id="wifiShare" type="hidden">
        <input id="paymentAmount" type="hidden">
        <div id="paymentEmptyState" class="payment-empty-state"><i>₹</i><strong>Select a customer</strong><small>The package and payment split will appear here.</small></div>
        <div id="paymentBreakdown" class="payment-breakdown" hidden>
            <div class="selected-package"><span><small id="summaryPackageName">PACKAGE</small><strong id="summaryCustomerName">Customer</strong></span><b id="summaryPackageAmount">₹0</b></div>
            <div class="split-line"><span>OTT reserved</span><strong id="summaryOtt">− ₹0</strong></div>
            <div class="split-line muted"><span>Percentage base</span><strong id="summaryDistributable">₹0</strong></div>
            <div class="share-grid">
                <div><i>OPERATOR</i><strong id="summaryOperator">₹0</strong><small><span id="summaryOperatorPercentage">{{ number_format(config('services.zostream_subscription.operator_percentage', 20), 0) }}</span>% share</small></div>
                <div><i>ZOSTREAM WIFI</i><strong id="summaryWifi">₹0</strong><small><span id="summaryWifiPercentage">{{ number_format(100 - config('services.zostream_subscription.operator_percentage', 20), 0) }}</span>% share</small></div>
            </div>
            <div class="razorpay-total"><span><small>AMOUNT TO COLLECT</small><strong id="summaryPayable">₹0</strong></span><em>WiFi share + branch OTT, if configured</em></div>
        </div>
        <button id="paymentButton" class="payment-submit" type="submit"><span>Pay with Cashfree</span><i>→</i></button>
        <small class="payment-security">🔒 Amount is recalculated and verified by the server.</small>
    </aside>
</form>
@else
<form class="collection-filter" method="GET" action="{{ route('isp.payments.index') }}">
    <input type="hidden" name="view" value="collections">
    @if(auth()->user()->isAdmin())
        <label><span>Router</span><select name="router_id"><option value="">All routers</option>@foreach($routers as $router)<option value="{{ $router->id }}" @selected($selectedRouterId === $router->id)>{{ $router->name }}</option>@endforeach</select></label>
    @endif
    <label><span>Collection month</span><input type="month" name="month" value="{{ $selectedMonth->format('Y-m') }}" max="{{ now()->format('Y-m') }}"></label>
    <button class="button primary" type="submit">View month</button>
</form>

@php
    $trend = $revenueDifference > 0 ? 'up' : ($revenueDifference < 0 ? 'down' : 'flat');
@endphp
<section class="collection-summary-grid">
    <article class="collection-summary-card revenue">
        <span>COLLECTED REVENUE</span>
        <strong>₹{{ number_format($collectionSummary->revenue, 2) }}</strong>
        <small>{{ $selectedMonth->format('F Y') }}</small>
    </article>
    <article class="collection-summary-card">
        <span>PAYMENTS</span>
        <strong>{{ number_format($collectionSummary->payment_count) }}</strong>
        <small>Completed transactions</small>
    </article>
    <article class="collection-summary-card">
        <span>PACKAGE VALUE</span>
        <strong>₹{{ number_format($collectionSummary->package_total, 2) }}</strong>
        <small>Gross value before revenue split</small>
    </article>
    <article class="collection-summary-card">
        <span>OPERATOR EARNINGS</span>
        <strong>₹{{ number_format($collectionSummary->operator_commission, 2) }}</strong>
        <small>Commission for selected month</small>
    </article>
</section>

<section class="revenue-comparison {{ $trend }}">
    <div>
        <span>PREVIOUS-MONTH COMPARISON</span>
        <h3>{{ $selectedMonth->format('F') }} vs {{ $previousMonth->format('F Y') }}</h3>
        <p>Previous revenue: <strong>₹{{ number_format($previousSummary->revenue, 2) }}</strong></p>
    </div>
    <div class="revenue-change">
        <i>{{ $trend === 'up' ? '↑' : ($trend === 'down' ? '↓' : '→') }}</i>
        <span><strong>{{ $revenueDifference >= 0 ? '+' : '−' }}₹{{ number_format(abs($revenueDifference), 2) }}</strong>
        <small>@if($revenuePercentage === null) No previous-month baseline @else {{ $revenuePercentage >= 0 ? '+' : '' }}{{ number_format($revenuePercentage, 1) }}% from previous month @endif</small></span>
    </div>
</section>

<section class="payment-history panel">
    <div class="panel-head"><div><span>COLLECTION HISTORY</span><h3>{{ $selectedMonth->format('F Y') }} transactions</h3></div><small>{{ $payments->total() }} records</small></div>
    <div class="payment-history-list">
    @forelse($payments as $payment)
        <article class="payment-history-item">
            <span class="payment-method-icon">{{ $payment->method === 'cashfree' ? 'C' : ($payment->method === 'razorpay' ? 'R' : '₹') }}</span>
            <div class="payment-history-copy"><strong>{{ $payment->customer?->name ?? 'Deleted customer' }}</strong><small>{{ ucfirst($payment->method) }} · {{ $payment->paid_at->format('d M Y, h:i A') }} · {{ $payment->operator?->name ?? 'Unknown operator' }}@if(auth()->user()->isAdmin() && $payment->customer?->router) · {{ $payment->customer->router->name }}@endif</small></div>
            <div class="payment-history-split"><span>Package ₹{{ number_format($payment->package_amount ?? $payment->amount, 0) }}</span><span>Operator ₹{{ number_format($payment->operator_commission ?? 0, 0) }}</span></div>
            <strong class="payment-history-amount">₹{{ number_format($payment->amount, 2) }}</strong>
            <a class="payment-invoice" href="{{ route('isp.payments.invoice', $payment) }}" title="Download invoice PDF" aria-label="Download invoice PDF">PDF</a>
            <form data-confirm="Delete this payment record?" method="POST" action="{{ route('isp.payments.destroy', $payment) }}">@csrf @method('DELETE')<button class="payment-delete" aria-label="Delete payment">×</button></form>
        </article>
    @empty
        <div class="payment-history-empty"><i>₹</i><strong>No payments yet</strong><small>Completed transactions will appear here.</small></div>
    @endforelse
    </div>
    {{ $payments->onEachSide(1)->links('isp.partials.pagination') }}
</section>
@endif

@if($activeView === 'collect')
<dialog id="paymentConfirmation" class="confirmation-dialog">
    <form method="dialog">
        <div class="confirmation-head"><span>CONFIRM PAYMENT</span><h3>Review before continuing</h3></div>
        <div class="confirmation-customer"><strong id="confirmCustomer"></strong><small id="confirmPackage"></small></div>
        <dl class="payment-summary">
            <div><dt>Package amount</dt><dd id="confirmPackageAmount"></dd></div>
            <div><dt>OTT deduction</dt><dd id="confirmOtt" class="deduction"></dd></div>
            <div><dt>Balance after OTT</dt><dd id="confirmDistributable"></dd></div>
            <div><dt>Local operator <span id="confirmOperatorPercentage"></span>%</dt><dd id="confirmCommission"></dd></div>
            <div><dt>ZoStream WiFi <span id="confirmWifiPercentage"></span>%</dt><dd id="confirmWifiShare"></dd></div>
            <div><dt>OTT added back</dt><dd id="confirmOttAdded"></dd></div>
            <div class="total"><dt>Cashfree amount</dt><dd id="confirmPayable"></dd></div>
        </dl>
        <p id="streamPhoneWarning" class="alert warning" hidden>No valid customer phone. You can continue with a manual payment; Zo Stream Mobile/TV will not activate.</p>
        <p class="confirmation-note">OTT deduction applies only to packages with Zo Stream when configured for the branch. Internet only packages use the full package amount for sharing.</p>
        <div class="confirmation-actions">
            <button class="button secondary" value="cancel">Cancel</button>
            <button id="confirmPaymentButton" class="button primary" value="default">Confirm payment</button>
        </div>
    </form>
</dialog>
@endif
@endsection
@if($activeView === 'collect')
@push('scripts')
<script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script>
<script>
(() => {
    const form = document.getElementById('paymentForm');
    const customer = document.getElementById('paymentCustomer');
    const packageSelect = document.getElementById('paymentPackage');
    const packageHelp = document.getElementById('paymentPackageHelp');
    const packageAmount = document.getElementById('packageAmount');
    const ottInput = document.getElementById('ottDeduction');
    const distributableInput = document.getElementById('distributableAmount');
    const commissionInput = document.getElementById('operatorCommission');
    const wifiShareInput = document.getElementById('wifiShare');
    const amount = document.getElementById('paymentAmount');
    const method = document.getElementById('paymentMethod');
    const button = document.getElementById('paymentButton');
    const emptyState = document.getElementById('paymentEmptyState');
    const breakdown = document.getElementById('paymentBreakdown');
    const dialog = document.getElementById('paymentConfirmation');
    const confirmButton = document.getElementById('confirmPaymentButton');
    const csrf = form.querySelector('input[name="_token"]').value;
    const defaultOttDeduction = 0;
    const defaultOperatorPercentage = Number(form.dataset.operatorPercentage || 20);
    let busy = false;
    const money = value => `₹${Number(value).toLocaleString('en-IN', {minimumFractionDigits: 0, maximumFractionDigits: 2})}`;

    const refreshPackages = () => {
        const customerOption = customer.selectedOptions[0];
        const hasCustomer = Boolean(customer.value);
        const currentPackageId = customerOption?.dataset.packageId || '';
        const allowedPackageIds = JSON.parse(customerOption?.dataset.packageIds || '[]').map(String);
        const unrestricted = allowedPackageIds.length === 0;
        let available = 0;

        [...packageSelect.options].forEach((option, index) => {
            if (index === 0) return;
            const show = hasCustomer && (unrestricted || allowedPackageIds.includes(option.value));
            option.hidden = !show;
            option.disabled = !show;
            if (show) available++;
        });

        packageSelect.disabled = !hasCustomer;
        packageSelect.options[0].textContent = hasCustomer ? 'Choose package' : 'Select a customer first';
        packageSelect.value = hasCustomer ? currentPackageId : '';
        if (packageSelect.selectedOptions[0]?.disabled || !packageSelect.value) {
            packageSelect.value = '';
        }
        packageHelp.textContent = hasCustomer
            ? `${available} package${available === 1 ? '' : 's'} available. Current customer package is selected by default.`
            : 'The customer\'s current package will be selected automatically.';
    };

    const refresh = () => {
        const option = customer.selectedOptions[0];
        const packageOption = packageSelect.selectedOptions[0];
        const price = Number(packageOption?.dataset.price || 0);
        const ottDeduction = packageSelect.selectedOptions[0]?.dataset.includesZostream === '0'
            ? 0 : Number(option?.dataset.ottDeduction || defaultOttDeduction);
        const operatorPercentage = Number(option?.dataset.operatorPercentage || defaultOperatorPercentage);
        const bandwidthOnly = option?.dataset.bandwidthOnly === '1';
        ['summaryOtt', 'summaryDistributable', 'summaryOperator', 'summaryWifi', 'confirmOtt', 'confirmDistributable', 'confirmCommission', 'confirmWifiShare', 'confirmOttAdded'].forEach(id => {
            const element = document.getElementById(id);
            if (element) element.parentElement.hidden = bandwidthOnly;
        });
        document.querySelector('.confirmation-note').hidden = bandwidthOnly;
        const wifiPercentage = 100 - operatorPercentage;
        const distributable = Math.max(0, price - ottDeduction);
        const commission = distributable * (operatorPercentage / 100);
        const wifiShare = distributable - commission;
        const cashfreeAmount = wifiShare + ottDeduction;
        packageAmount.value = price > 0 ? price.toFixed(2) : '';
        ottInput.value = ottDeduction.toFixed(2);
        distributableInput.value = price > ottDeduction ? distributable.toFixed(2) : '';
        commissionInput.value = price > ottDeduction ? commission.toFixed(2) : '';
        wifiShareInput.value = price > ottDeduction ? wifiShare.toFixed(2) : '';
        amount.value = price > ottDeduction ? cashfreeAmount.toFixed(2) : '';
        emptyState.hidden = price > 0;
        breakdown.hidden = price <= 0;
        if (price > 0) {
            document.getElementById('summaryPackageName').textContent = packageOption.dataset.package || 'PACKAGE';
            document.getElementById('summaryCustomerName').textContent = option.textContent.trim();
            document.getElementById('summaryPackageAmount').textContent = money(price);
            document.getElementById('summaryOtt').textContent = `− ${money(ottDeduction)}`;
            document.getElementById('summaryDistributable').textContent = money(distributable);
            document.getElementById('summaryOperator').textContent = money(commission);
            document.getElementById('summaryWifi').textContent = money(wifiShare);
            document.getElementById('summaryOperatorPercentage').textContent = operatorPercentage.toLocaleString('en-IN');
            document.getElementById('summaryWifiPercentage').textContent = wifiPercentage.toLocaleString('en-IN');
            document.getElementById('summaryPayable').textContent = money(cashfreeAmount);
        }
        button.querySelector('span').textContent = method.value === 'cashfree' ? 'Pay with Cashfree' : 'Record payment';
    };
    customer.addEventListener('change', () => {
        refreshPackages();
        refresh();
    });
    packageSelect.addEventListener('change', refresh);
    method.addEventListener('change', refresh);
    refreshPackages();
    refresh();

    const startCashfree = async () => {
        if (typeof Cashfree === 'undefined') {
            alert('Cashfree Checkout could not be loaded. Check the internet connection and retry.');
            return;
        }

        busy = true;
        button.disabled = true;
        button.querySelector('span').textContent = 'Creating secure order…';
        try {
            const response = await fetch(form.dataset.checkoutUrl, {
                method: 'POST',
                body: new FormData(form),
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            });
            const checkout = await response.json();
            if (!response.ok) throw new Error(checkout.message || 'Unable to create Cashfree order.');

            const cashfree = Cashfree({mode: checkout.mode});
            const checkoutResult = await cashfree.checkout({
                paymentSessionId: checkout.payment_session_id,
                redirectTarget: '_modal',
            });
            button.querySelector('span').textContent = 'Verifying payment…';
            const verified = await fetch(form.dataset.completeUrl, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    checkout_id: checkout.checkout_id,
                    order_id: checkout.order_id,
                }),
            });
            const result = await verified.json();
            if (!verified.ok) {
                throw new Error(result.message || checkoutResult?.error?.message || 'Payment verification failed.');
            }
            window.location.href = result.redirect;
        } catch (error) {
            busy = false;
            button.disabled = false;
            refresh();
            alert(error.message);
        }
    };

    form.addEventListener('submit', event => {
        event.preventDefault();
        if (busy || !form.reportValidity()) return;
        if (!amount.value || Number(amount.value) <= 0) {
            alert('Package amount must be greater than the OTT deduction.');
            return;
        }
        const option = customer.selectedOptions[0];
        const ottDeduction = packageSelect.selectedOptions[0]?.dataset.includesZostream === '0'
            ? 0 : Number(option?.dataset.ottDeduction || defaultOttDeduction);
        const operatorPercentage = Number(option?.dataset.operatorPercentage || defaultOperatorPercentage);
        const bandwidthOnly = option?.dataset.bandwidthOnly === '1';
        ['summaryOtt', 'summaryDistributable', 'summaryOperator', 'summaryWifi', 'confirmOtt', 'confirmDistributable', 'confirmCommission', 'confirmWifiShare', 'confirmOttAdded'].forEach(id => {
            const element = document.getElementById(id);
            if (element) element.parentElement.hidden = bandwidthOnly;
        });
        document.querySelector('.confirmation-note').hidden = bandwidthOnly;
        document.getElementById('streamPhoneWarning').hidden = packageSelect.selectedOptions[0]?.dataset.includesZostream === '0' || (option?.dataset.phone || '').replace(/\D/g, '').slice(-10).length === 10;
        const wifiPercentage = 100 - operatorPercentage;
        document.getElementById('confirmCustomer').textContent = option.textContent.trim();
        document.getElementById('confirmPackage').textContent = packageSelect.selectedOptions[0]?.dataset.package || 'No package';
        document.getElementById('confirmPackageAmount').textContent = `₹${Number(packageAmount.value).toLocaleString('en-IN')}`;
        document.getElementById('confirmOtt').textContent = `− ₹${ottDeduction.toLocaleString('en-IN')}`;
        document.getElementById('confirmDistributable').textContent = `₹${Number(distributableInput.value).toLocaleString('en-IN')}`;
        document.getElementById('confirmOperatorPercentage').textContent = operatorPercentage.toLocaleString('en-IN');
        document.getElementById('confirmWifiPercentage').textContent = wifiPercentage.toLocaleString('en-IN');
        document.getElementById('confirmCommission').textContent = `₹${Number(commissionInput.value).toLocaleString('en-IN')}`;
        document.getElementById('confirmWifiShare').textContent = `₹${Number(wifiShareInput.value).toLocaleString('en-IN')}`;
        document.getElementById('confirmOttAdded').textContent = `+ ₹${ottDeduction.toLocaleString('en-IN')}`;
        document.getElementById('confirmPayable').textContent = `₹${Number(amount.value).toLocaleString('en-IN')}`;
        dialog.showModal();
    });

    confirmButton.addEventListener('click', event => {
        event.preventDefault();
        dialog.close();
        if (method.value === 'cashfree') {
            startCashfree();
            return;
        }
        HTMLFormElement.prototype.submit.call(form);
    });
})();
</script>
@endpush
@endif
