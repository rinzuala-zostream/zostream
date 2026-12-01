<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $content['title'] }} · PPV report · Zo Stream</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#0b1220;color:#eef4ff;font:16px system-ui,sans-serif}main{max-width:1040px;margin:auto;padding:36px 20px}header{display:flex;gap:24px;align-items:center;margin:32px 0}img{width:110px;max-height:165px;object-fit:cover;border-radius:14px}h1{font-size:clamp(26px,5vw,40px);margin:8px 0}h2{font-size:20px}p,small,dt{color:#a8b7cc}a{color:#72e0d4}nav{display:flex;gap:8px;flex-wrap:wrap;margin:24px 0}nav a,.refresh{display:inline-block;padding:10px 16px;border:1px solid #33445c;border-radius:24px;text-decoration:none}nav a[aria-current=page]{background:#72e0d4;color:#0b1220;border-color:#72e0d4}.metrics{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}article,.titles{padding:22px;background:#131f32;border:1px solid #293a52;border-radius:16px}dt{font-size:14px}dd{font-size:30px;font-weight:750;margin:12px 0 0;overflow-wrap:anywhere}dd small{font-size:16px}.titles{margin-top:24px}ul{list-style:none;padding:0}li{display:flex;gap:16px;justify-content:space-between;padding:14px 0;border-bottom:1px solid #293a52}.child-info{display:grid;gap:6px}.child-info small{font-size:12px;line-height:1.6}.child-price{white-space:nowrap;font-weight:700}footer{margin-top:24px;line-height:1.7}.brand{font-weight:800;letter-spacing:.15em;color:#72e0d4}.status{font-size:14px;color:#a8b7cc}.price-breakdown{margin-top:24px}.price-breakdown dl{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.price-breakdown dl div{padding:16px;background:#131f32;border:1px solid #293a52;border-radius:12px}.price-breakdown dd{font-size:18px;color:#72e0d4}.explain{font-size:13px;line-height:1.7}@media(max-width:650px){.price-breakdown dl{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:520px){.metrics{grid-template-columns:1fr}header{gap:14px}img{width:80px}li{flex-wrap:wrap}.child-price{width:100%}}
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
            <h2>Price breakdown</h2>
            <dl>
                <div><dt>Base amount</dt><dd>INR {{ number_format($content['price_breakdown']['base_amount'], 2) }}</dd></div>
                @if($content['price_breakdown']['gst_enabled'])<div><dt>GST · {{ number_format($content['price_breakdown']['gst_percent'], 2) }}%</dt><dd>+ INR {{ number_format($content['price_breakdown']['gst_amount'], 2) }}</dd></div>@endif
                @if($content['price_breakdown']['platform_fee_enabled'])<div><dt>Platform fee</dt><dd>+ INR {{ number_format($content['price_breakdown']['platform_fee_amount'], 2) }}</dd></div>@endif
                <div><dt>Total customer pays</dt><dd>INR {{ number_format($content['price_breakdown']['total_collect_amount'], 2) }}</dd></div>
            </dl>
            <p class="explain">Total price = base price + GST + platform fee (when enabled).</p>
            @if($content['price_breakdown']['share_enabled'])
                <p>Revenue shares are calculated from the base price. GST and platform fee are not included in the split.</p>
                <p>Zo Stream receives {{ number_format($content['price_breakdown']['zostream_share_percent'], 2) }}% (INR {{ number_format($content['price_breakdown']['zostream_share_amount'], 2) }}). The content owner receives {{ number_format($content['price_breakdown']['content_owner_share_percent'], 2) }}% (INR {{ number_format($content['price_breakdown']['content_owner_share_amount'], 2) }}).</p>
            @endif
        </section>
    @endif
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
