<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $content['title'] }} · PPV report · Zo Stream</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#0b1220;color:#eef4ff;font:16px system-ui,sans-serif}main{max-width:1040px;margin:auto;padding:36px 20px}header{display:flex;gap:24px;align-items:center;margin:32px 0}img{width:110px;max-height:165px;object-fit:cover;border-radius:14px}h1{font-size:clamp(26px,5vw,40px);margin:8px 0}h2{font-size:20px}p,small,dt{color:#a8b7cc}a{color:#72e0d4}nav{display:flex;gap:8px;flex-wrap:wrap;margin:24px 0}nav a,.refresh{display:inline-block;padding:10px 16px;border:1px solid #33445c;border-radius:24px;text-decoration:none}nav a[aria-current=page]{background:#72e0d4;color:#0b1220;border-color:#72e0d4}.metrics{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}article,.titles{padding:22px;background:#131f32;border:1px solid #293a52;border-radius:16px}dt{font-size:14px}dd{font-size:30px;font-weight:750;margin:12px 0 0;overflow-wrap:anywhere}dd small{font-size:16px}.titles{margin-top:24px}ul{list-style:none;padding:0}li{display:flex;gap:16px;justify-content:space-between;padding:14px 0;border-bottom:1px solid #293a52}.child-info{display:grid;gap:6px}.child-info small{font-size:12px;line-height:1.6}.child-price{white-space:nowrap;font-weight:700}footer{margin-top:24px;line-height:1.7}.brand{font-weight:800;letter-spacing:.15em;color:#72e0d4}.status{font-size:14px;color:#a8b7cc}.price-breakdown{margin-top:24px;padding:16px;background:#1b2738;border:1px solid #33445c;border-radius:12px}.price-breakdown>h2{margin:0;font-size:16px}.price-breakdown>p{font-size:13px;line-height:1.6}.price-breakdown dl{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;padding:12px 0;margin:0;border-bottom:1px solid #33445c}.price-breakdown dl div{padding:12px;background:#111827;border:1px solid #39475c;border-radius:10px}.price-breakdown dt{font-size:11px;color:#c5d0df}.price-breakdown dd{margin:6px 0 0;font-size:17px;color:#eef4ff}.price-breakdown dl .disabled-fee{opacity:.82}.price-breakdown dl .total-paid{border-color:#6485bb;background:#26364d}.price-breakdown dl .total-paid dd{color:#a9c5ff}.shareable-amount{display:flex;justify-content:space-between;align-items:center;gap:14px;margin-top:12px;padding:13px 14px;background:#26364d;border:1px solid #6485bb;border-radius:10px}.shareable-amount span{font-size:13px;font-weight:700}.shareable-amount strong{font-size:20px;color:#a9c5ff;white-space:nowrap}.shareable-amount small{display:block;margin-top:5px;font-size:11px;color:#c5d0df;font-weight:400}.share-totals{margin-top:14px}.share-totals h3{margin:0 0 4px;font-size:15px}.share-totals>p{font-size:12px}.share-card{margin-top:10px;padding:14px;background:#111827;border:1px solid #39475c;border-radius:12px}.share-card h4{margin:0 0 10px;color:#c5d0df;font-size:12px}.share-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.share-grid>div{padding:11px;background:#0b1220;border:1px solid #39475c;border-radius:9px}.share-grid span,.share-grid small{display:block;color:#c5d0df;font-size:11px;line-height:1.5}.share-grid strong{display:block;margin:5px 0;font-size:19px;color:#a9c5ff}.share-note{margin:10px 0 0;font-size:11px;line-height:1.5}.explain{font-size:12px;line-height:1.6}@media(max-width:650px){.price-breakdown dl{grid-template-columns:repeat(2,minmax(0,1fr))}.share-grid{grid-template-columns:1fr}}@media(max-width:520px){.metrics{grid-template-columns:1fr}header{gap:14px}img{width:80px}li{flex-wrap:wrap}.child-price{width:100%}}
        .payout-metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin-bottom:0}.payout-metrics dd{font-size:22px}.payout-table{overflow-x:auto}.payout-table table{width:100%;border-collapse:collapse;text-align:left}.payout-table th,.payout-table td{padding:14px 10px;border-bottom:1px solid #293a52}.payout-table th{color:#a8b7cc;font-size:14px}.payout-table td:last-child{font-weight:700;white-space:nowrap}@media(max-width:650px){.payout-metrics{grid-template-columns:1fr}}
    </style>
</head>
<body>
<main>
    <div class="brand">ZO STREAM</div>
    <header>
        @if($content['poster'])<img src="{{ $content['poster'] }}" alt="{{ $content['title'] }} poster">@endif
        <div><small>{{ ucfirst($content['type']) }} · PPV sales report</small><h1>{{ $content['title'] }}</h1><span class="status">{{ $content['status'] }}</span></div>
    </header>
    <nav aria-label="Report period">
        @foreach(['all' => 'All time', 'today' => 'Today', 'month' => 'This month'] as $key => $label)
            <a href="?period={{ $key }}" @if($period === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <dl class="metrics">
        <article><dt>Base price</dt><dd>{{ $content['price'] === null ? 'See prices below' : 'INR '.number_format($content['price'], 2) }}</dd></article>
        <article><dt>Completed purchases · Lei tawh zat</dt><dd>{{ number_format($summary['purchases']) }}</dd></article>
        <article><dt>Successful payment total</dt><dd>
            @forelse($summary['currencies'] as $currency => $amount)
                <div><small>{{ $currency }}</small> {{ number_format($amount, 2) }}</div>
            @empty INR 0.00 @endforelse
        </dd></article>
        <article><dt>Refunded / Cancelled payments</dt><dd>{{ number_format($summary['refunds']) }} / {{ number_format($summary['cancelled']) }}</dd></article>
    </dl>
    @if($content['price_breakdown'])
        <section class="price-breakdown">
            <h2>Amount collected and revenue split</h2>
            <p>Customer total includes GST and platform fee. Revenue shares use the original PPV base; subscription discounts come out of Zo Stream's share.</p>
            <dl>
                <div><dt>Base amount</dt><dd>INR {{ number_format($content['price_breakdown']['base_amount'], 2) }}</dd></div>
                <div class="{{ $content['price_breakdown']['gst_enabled'] ? '' : 'disabled-fee' }}"><dt>{{ $content['price_breakdown']['gst_enabled'] ? 'GST · '.number_format($content['price_breakdown']['gst_percent'], 2).'%' : 'GST (off)' }}</dt><dd>INR {{ number_format($content['price_breakdown']['gst_amount'], 2) }}</dd></div>
                <div class="{{ $content['price_breakdown']['platform_fee_enabled'] ? '' : 'disabled-fee' }}"><dt>{{ $content['price_breakdown']['platform_fee_enabled'] ? 'Platform fee' : 'Platform fee (off)' }}</dt><dd>INR {{ number_format($content['price_breakdown']['platform_fee_amount'], 2) }}</dd></div>
                <div class="total-paid"><dt>Customer pays</dt><dd>INR {{ number_format($content['price_breakdown']['total_collect_amount'], 2) }}</dd></div>
            </dl>
            <p class="explain">Total customer price = PPV base + GST + platform fee. Revenue share excludes GST and platform fee.</p>
            <div class="shareable-amount"><div><span>Collected amount available for sharing</span><small>Customer payment INR {{ number_format($content['price_breakdown']['total_collect_amount'], 2) }} − GST INR {{ number_format($content['price_breakdown']['gst_amount'], 2) }} − platform fee INR {{ number_format($content['price_breakdown']['platform_fee_amount'], 2) }}.</small></div><strong>INR {{ number_format($content['price_breakdown']['shareable_collected_amount'], 2) }}</strong></div>
            @if($content['price_breakdown']['share_enabled'] || count($shareTotals))
                @if($content['price_breakdown']['share_enabled'])
                <p>The content owner share is calculated from the original PPV base. Any subscription discount is deducted from Zo Stream's share. GST and platform fee are excluded.</p>
                <p>For one purchase, Zo Stream receives INR {{ number_format($content['price_breakdown']['zostream_share_amount'], 2) }} and the content owner receives INR {{ number_format($content['price_breakdown']['content_owner_share_amount'], 2) }}.</p>
                @endif
                <div class="share-totals">
                    <h3>Recorded purchase share totals</h3>
                    <p>{{ number_format($summary['purchases']) }} purchases · totals follow the selected report period.</p>
                    <p>Uses the same recorded shares as owner payments. Older purchases retain the existing pricing basis. Free grants and duplicate transactions are excluded.</p>
                    @forelse($shareTotals as $shares)
                        <article class="share-card">
                            <h4>{{ $shares['currency'] }} · {{ number_format($shares['purchase_count']) }} purchases</h4>
                            @if($shares['issue_count'] ?? 0)<p>{{ $shares['issue_count'] }} purchases have inconsistent source data and are excluded from these totals.</p>@endif
                            <div class="share-grid">
                                <div><span>Zo Stream share</span><strong>{{ number_format($shares['zostream_share'], 2) }}</strong><small>Base share {{ number_format($shares['zostream_gross_share'], 2) }} − subscription discounts {{ number_format($shares['subscription_discount'], 2) }}@if($shares['price_adjustment'] ?? 0) + recorded price difference {{ number_format($shares['price_adjustment'], 2) }}@endif</small></div>
                                <div><span>Content owner share</span><strong>{{ number_format($shares['content_owner_share'], 2) }}</strong><small>Sum of recorded owner shares, rounded per purchase.</small></div>
                            </div>
                            <p class="share-note">Collected {{ $shares['currency'] }} {{ number_format($shares['total_collected'], 2) }} · Available to share after GST and platform fee {{ $shares['currency'] }} {{ number_format($shares['shareable_collected'], 2) }}.</p>
                        </article>
                    @empty
                        <p class="explain">No share totals available in this report period.</p>
                    @endforelse
                </div>
            @endif
        </section>
    @endif
    <section class="titles" aria-labelledby="owner-payout-heading">
        <h2 id="owner-payout-heading">Content owner share &amp; payouts</h2>
        <p class="explain">Earnings follow the selected sales period. Paid amounts include all payouts allocated to those sales, even when paid later. Each currency is reported separately.</p>
        @if($ownerPayouts === null)
            <p>Owner payout details are not available yet.</p>
        @else
            @forelse($ownerPayouts['totals'] as $total)
                <article class="share-card">
                    <h3>{{ $total['currency'] }} · {{ $total['status'] }}</h3>
                    <dl class="payout-metrics">
                        <div><dt>Owner share earned</dt><dd>{{ $total['currency'] }} {{ number_format($total['earned'], 2) }}</dd></div>
                        <div><dt>Paid to owner</dt><dd>{{ $total['currency'] }} {{ number_format($total['paid'], 2) }}</dd></div>
                        <div><dt>{{ $total['balance'] < 0 ? 'Owner credit balance' : 'Outstanding balance' }}</dt><dd>{{ $total['currency'] }} {{ number_format(abs($total['balance']), 2) }}</dd></div>
                    </dl>
                    @if($total['issue_count'])<p class="explain">{{ number_format($total['issue_count']) }} purchases need data review and are excluded from earned amounts.</p>@endif
                    @if($total['balance'] < 0)<p class="explain">Recorded payouts exceed current earnings. This credit needs reconciliation.</p>@endif
                </article>
            @empty
                <p>No owner earnings in this report period.</p>
            @endforelse
            <h3>Owner payout history</h3>
            <p class="explain">Amounts show only the part of each payout allocated to this content and selected sales period.</p>
            @if(count($ownerPayouts['payments']))
                <div class="payout-table"><table><thead><tr><th scope="col">Paid on (IST)</th><th scope="col">Amount paid</th></tr></thead><tbody>
                    @foreach($ownerPayouts['payments'] as $payment)
                        <tr><td>{{ \Carbon\CarbonImmutable::parse($payment['paid_on'])->format('d M Y') }}</td><td>{{ $payment['currency'] }} {{ number_format($payment['amount'], 2) }}</td></tr>
                    @endforeach
                </tbody></table></div>
            @else
                <p>No payouts recorded for these sales.</p>
            @endif
        @endif
    </section>
    @if($children->isNotEmpty())
        <section class="titles"><h2>Season & episode prices</h2><ul>
            @foreach($children as $child)
                <li><div class="child-info"><a href="{{ $child['url'] }}">{{ ucfirst($child['type']) }} · {{ $child['title'] }}</a><small>Base price: INR {{ number_format($child['price_breakdown']['base_amount'], 2) }} · GST: {{ $child['price_breakdown']['gst_enabled'] ? 'INR '.number_format($child['price_breakdown']['gst_amount'], 2).' at '.number_format($child['price_breakdown']['gst_percent'], 2).'%' : 'not added' }} · Platform fee: {{ $child['price_breakdown']['platform_fee_enabled'] ? 'INR '.number_format($child['price_breakdown']['platform_fee_amount'], 2) : 'not added' }} @if($child['price_breakdown']['share_enabled']) · Zo Stream share: {{ number_format($child['price_breakdown']['zostream_share_percent'], 2) }}% (INR {{ number_format($child['price_breakdown']['zostream_share_amount'], 2) }}) · Content owner share: {{ number_format($child['price_breakdown']['content_owner_share_percent'], 2) }}% (INR {{ number_format($child['price_breakdown']['content_owner_share_amount'], 2) }})@endif · Total customer pays: INR {{ number_format($child['price_breakdown']['total_collect_amount'], 2) }}</small></div><span class="child-price">Base INR {{ number_format($child['price'], 2) }}</span></li>
            @endforeach
        </ul></section>
    @endif
    <footer><p>Purchase counts represent successful payments, including repeat purchases. Amounts show recorded successful payments, before fees; refunds and cancellations are shown separately when recorded. Each currency is reported separately.</p>
        <p>Period boundaries use India time (IST). Updated {{ $updatedAt->format('d M Y, h:i:s A') }} IST.</p>
        <a class="refresh" href="?period={{ $period }}">Refresh report</a>
    </footer>
</main>
</body>
</html>
