<section class="partner-panel">
    <header class="partner-panel-head"><div><span class="partner-eyebrow">PARTNER HISTORY</span><h3>Activity & access changes</h3><p>The latest 30 service, settlement and control actions for this sub-branch.</p></div></header>
    @include('isp.partners.activity-list', ['activityItems' => $audits])
</section>
