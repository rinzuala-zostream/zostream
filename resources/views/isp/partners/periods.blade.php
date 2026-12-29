<section class="partner-panel">
    <header class="partner-panel-head"><div><span class="partner-eyebrow">SERVICE SHARING HISTORY</span><h3>Periods starting in {{ $reportDate->format('F Y') }}</h3><p>Each period retains its original package price and sharing percentage.</p></div><span class="partner-count">{{ $periods->total() }} {{ Str::plural('period', $periods->total()) }}</span></header>
    <div class="partner-period-totals"><div><small>Service value</small><strong>₹{{ number_format($monthly->service_value, 2) }}</strong></div><div><small>A share</small><strong>₹{{ number_format($monthly->parent_share, 2) }}</strong></div><div><small>B share</small><strong>₹{{ number_format($monthly->branch_share, 2) }}</strong></div></div>
    <div class="table-wrap partner-table"><table><thead><tr><th>Customer / package</th><th>Service period</th><th>Package value</th><th>A share</th><th>B share</th><th>Recorded</th></tr></thead><tbody>
    @forelse($periods as $period)
        <tr><td><strong>{{ $period->customer_name }}</strong><small>{{ $period->username }} · {{ $period->package_name }}</small></td><td><strong>{{ $period->starts_on->format('d M Y') }}</strong><small>through {{ $period->ends_on->format('d M Y') }}</small></td><td class="partner-money">₹{{ number_format($period->service_value, 2) }}</td><td class="partner-money">₹{{ number_format($period->parent_share, 2) }}<small>{{ $period->parent_percentage }}%</small></td><td class="partner-money">₹{{ number_format($period->branch_share, 2) }}</td><td>{{ $period->created_at->format('d M Y') }}<small>{{ $period->created_at->format('H:i') }}</small></td></tr>
    @empty<tr><td colspan="6"><div class="partner-empty compact"><span aria-hidden="true">▤</span><h3>No service periods this month</h3><p>Select another service start month or record a customer renewal.</p></div></td></tr>@endforelse
    </tbody></table></div>
    {{ $periods->onEachSide(1)->links('isp.partials.pagination') }}
</section>
