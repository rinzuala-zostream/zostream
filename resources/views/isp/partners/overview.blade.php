<div class="partner-overview-grid">
    <section class="partner-panel">
        <header class="partner-panel-head"><div><span class="partner-eyebrow">SERVICE VALUE</span><h3>{{ $reportDate->format('F Y') }}</h3><p>Full service periods that start this month.</p></div><a class="partner-text-link" href="{{ $tabUrl('periods') }}">View periods <span aria-hidden="true">↗</span></a></header>
        <div class="partner-month-total"><small>RECORDED PACKAGE VALUE</small><strong>₹{{ number_format($monthly->service_value, 2) }}</strong><span>{{ $periods->total() }} {{ Str::plural('service period', $periods->total()) }}</span></div>
        <div class="partner-month-split"><div><span class="partner-share-dot"></span><small>Parent A share</small><strong>₹{{ number_format($monthly->parent_share, 2) }}</strong></div><div><span class="partner-share-dot sub"></span><small>Sub-branch B share</small><strong>₹{{ number_format($monthly->branch_share, 2) }}</strong></div></div>
        <p class="partner-footnote">Service value records sharing owed between B and A. It does not confirm money collected from customers.</p>
    </section>
    <section class="partner-panel">
        <header class="partner-panel-head"><div><span class="partner-eyebrow">CUSTOMER SERVICE</span><h3>Your branch at a glance</h3><p>Current plan validity across {{ $branch->name }}.</p></div></header>
        <div class="partner-customer-stats"><div><strong>{{ $customerStats['total'] }}</strong><span>Total customers</span></div><div><strong>{{ $customerStats['valid'] }}</strong><span>Valid active plans</span></div><div><strong>{{ $customerStats['expired'] }}</strong><span>Expired plans</span></div></div>
        <a class="partner-shortcut" href="{{ $tabUrl('customers') }}"><span class="partner-shortcut-icon" aria-hidden="true">♙</span><div><strong>{{ $canSubmit ? 'Manage service renewals' : 'Review customer access' }}</strong><small>{{ $canSubmit ? 'Renew a plan and record A/B sharing.' : 'Inspect plans and manage individual access.' }}</small></div><span aria-hidden="true">→</span></a>
        <a class="partner-shortcut" href="{{ $tabUrl('settlements') }}"><span class="partner-shortcut-icon" aria-hidden="true">₹</span><div><strong>{{ $canManage && $pendingCount ? 'Review '.$pendingCount.' pending settlements' : 'Open settlements' }}</strong><small>{{ $canSubmit ? 'Submit payments made to A and track confirmation.' : 'Confirm receipts and check the outstanding balance.' }}</small></div><span aria-hidden="true">→</span></a>
    </section>
</div>
<section class="partner-panel">
    <header class="partner-panel-head"><div><span class="partner-eyebrow">LATEST UPDATES</span><h3>Recent activity</h3></div><a class="partner-text-link" href="{{ $tabUrl('activity') }}">View activity <span aria-hidden="true">↗</span></a></header>
    @include('isp.partners.activity-list', ['activityItems' => $audits->take(5)])
</section>
