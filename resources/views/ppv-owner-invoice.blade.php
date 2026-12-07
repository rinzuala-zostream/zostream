<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $number }} · Zo Stream</title>
    <style>
        @page { margin: 38px 42px; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #192b3e; font: 11px/1.5 DejaVu Sans, sans-serif; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td, th { vertical-align: top; overflow-wrap: break-word; }
        .header { border-bottom: 3px solid #078ce5; margin-bottom: 22px; }
        .header td { padding: 0 0 18px; vertical-align: middle; }
        .brand-cell { width: 55%; }
        .logo { width: 68px; height: 68px; vertical-align: middle; }
        .brand { display: inline-block; vertical-align: middle; margin-left: 8px; }
        .brand-name { font-size: 23px; font-weight: bold; letter-spacing: -1px; }
        .brand-subtitle { font-size: 8px; color: #64748b; letter-spacing: 1px; text-transform: uppercase; }
        h1 { margin: 0; font-size: 25px; font-weight: normal; }
        .right { text-align: right; }
        .label { color: #64748b; font-size: 8px; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; }
        .number { margin-top: 6px; font-size: 9px; overflow-wrap: break-word; }
        .issued { margin-top: 6px; font-size: 9px; color: #64748b; }
        .identity td { width: 50%; padding: 0 20px 20px 0; }
        .identity td + td { padding-right: 0; padding-left: 20px; border-left: 1px solid #e2e8f0; }
        .identity-name { margin-top: 7px; font-size: 15px; font-weight: bold; overflow-wrap: break-word; }
        .muted { color: #64748b; font-size: 9px; line-height: 1.6; }
        .coverage { margin: 5px 0 22px; padding: 17px 20px; border: 1px solid #d9e9f5; background: #f2f8fd; }
        .coverage td { padding-top: 7px; }
        .coverage .period { width: 72%; }
        .dates { margin-bottom: 4px; font-size: 16px; font-weight: bold; }
        .count { font-size: 11px; line-height: 1.8; }
        .count b { font-size: 23px; line-height: 1.2; color: #087ec1; }
        h2 { margin: 0 0 4px; font-size: 15px; }
        .summary { margin-top: 14px; }
        .summary th { padding: 10px 9px; background: #edf2f7; color: #526477; font-size: 8px; text-align: left; }
        .summary td { padding: 15px 9px; border-bottom: 1px solid #e2e8f0; vertical-align: middle; }
        .summary th.money, .summary td.money { text-align: right; }
        .summary .currency { width: 12%; }
        .summary .amount { width: 21%; }
        .summary .status-col { width: 25%; }
        .money { white-space: nowrap; }
        .balance { background: #f2f8fd; color: #086ca7; font-weight: bold; }
        .status { display: inline-block; padding: 4px 7px; background: #edf2f7; color: #475569; font-size: 8px; font-weight: bold; border-radius: 4px; }
        .status-paid { background: #e7f5ee; color: #18734d; }
        .status-partial, .status-unpaid { background: #fff4df; color: #8a5b13; }
        .status-credit { background: #e7f2fc; color: #086ca7; }
        .status-issue { background: #fff0ee; color: #a4372c; }
        .notice { margin: 12px 0; padding: 10px 12px; background: #fff4df; color: #805416; font-size: 9px; }
        .adjustment { margin: 10px 0 0; }
        .payment-note { margin-top: 18px; padding: 12px 0; border-bottom: 1px solid #e2e8f0; }
        .payment-note .label { margin-bottom: 5px; }
        .footer { margin-top: 25px; }
        .footer p { margin: 7px 0; }
        .footer-brand { color: #192b3e; font-size: 11px; font-weight: bold; }
        .keep-together { page-break-inside: avoid; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
@php
    $zone = 'Asia/Kolkata';
    $date = fn ($value) => \Carbon\CarbonImmutable::parse($value, $zone)->timezone($zone)->format('d M Y');
    $current = $live ?? $statement;
    $count = $current['sales_count'] ?? $statement['sales_count'];
    $summary = $current['payment_summary'] ?? [
        'count' => count($statement['payments'] ?? []),
        'last_paid_on' => collect($statement['payments'] ?? [])->max('paid_on'),
    ];
    $original = collect($statement['totals'])->keyBy('currency');
    $statusClasses = ['Paid' => 'paid', 'Partially paid' => 'partial', 'Unpaid' => 'unpaid', 'Credit' => 'credit', 'Data issue' => 'issue'];
@endphp
<table class="header">
    <tr>
        <td class="brand-cell">
            <img class="logo" src="{{ public_path('images/zostream-app-logo.png') }}" alt="Zo Stream mobile app logo">
            <div class="brand">
                <div class="brand-name">Zo Stream</div>
                <div class="brand-subtitle">PPV owner settlement</div>
            </div>
        </td>
        <td class="right">
            <h1>INVOICE</h1>
            <div class="number">{{ $number }}</div>
            <div class="issued">Issued {{ $date($statement['issued_at']) }}</div>
        </td>
    </tr>
</table>
<table class="identity">
    <tr>
        <td>
            <div class="label">Payable to</div>
            <div class="identity-name">{{ $statement['owner_name'] }}</div>
            <div class="muted">Content owner</div>
        </td>
        <td>
            <div class="label">Content</div>
            <div class="identity-name">{{ $statement['content_title'] }}</div>
            <div class="muted">Pay-per-view revenue share</div>
        </td>
    </tr>
</table>
<div class="coverage keep-together">
    <div class="label">Invoice covers PPV purchases from</div>
    <table><tr>
        <td class="period">
            <div class="dates">{{ $date($statement['start']) }} &ndash; {{ $date($statement['end']) }}</div>
            <div class="muted">Both dates included · India Standard Time</div>
        </td>
        <td class="right count"><b>{{ number_format($count) }}</b> PPV purchases</td>
    </tr></table>
    @if($count !== $statement['sales_count'])
        <div class="muted">{{ number_format($statement['sales_count']) }} purchases at issue; count updated for adjustments.</div>
    @endif
</div>
<h2>Settlement summary</h2>
<div class="muted">{{ $live ? 'Payment status as of '.now($zone)->format('d M Y, H:i').' IST' : 'Payment status at invoice issue' }}</div>
@if(collect($current['totals'])->sum('issue_count') > 0)
    <div class="notice">Source payment data has an issue. Affected totals are incomplete.</div>
@endif
<table class="summary">
    <thead><tr>
        <th class="currency">Currency</th>
        <th class="money amount">Owner share</th>
        <th class="money amount">Paid</th>
        <th class="money amount balance">Outstanding</th>
        <th class="status-col">Status</th>
    </tr></thead>
    <tbody>
        @forelse($current['totals'] as $total)
            <tr>
                <td><b>{{ $total['currency'] }}</b></td>
                <td class="money">{{ number_format($total['earned_cents']/100, 2) }}</td>
                <td class="money">{{ number_format($total['paid_cents']/100, 2) }}</td>
                <td class="money balance">{{ number_format($total['balance_cents']/100, 2) }}</td>
                <td><span class="status status-{{ $statusClasses[$total['status']] ?? 'other' }}">{{ $total['status'] }}</span></td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">No owner earnings in this period.</td></tr>
        @endforelse
    </tbody>
</table>
@foreach($current['totals'] as $total)
    @php($issuedAmount = $original->get($total['currency'])['earned_cents'] ?? 0)
    @if($issuedAmount !== $total['earned_cents'])
        <p class="muted adjustment">{{ $total['currency'] }} owner share at issue: {{ number_format($issuedAmount/100, 2) }} · Adjustment: {{ number_format(($total['earned_cents']-$issuedAmount)/100, 2) }}</p>
    @endif
@endforeach
<div class="payment-note keep-together">
    <div class="label">Payments applied</div>
    <div>{{ number_format($summary['count']) }} owner payment(s) applied to this period.@if($summary['last_paid_on']) Last payment: {{ $date($summary['last_paid_on']) }}.@endif</div>
</div>
<div class="footer keep-together">
    <div class="footer-brand">Zo Stream <span class="muted">/ Owner settlement statement</span></div>
    <p class="muted">Purchase window: {{ $statement['start'] }} 00:00:00 to {{ $statement['end'] }} 23:59:59 IST. Purchase count excludes duplicate, refunded and non-purchase records.</p>
    <p class="muted">Original invoice amounts are preserved; this summary includes subsequent payments and adjustments for the covered dates. A negative outstanding amount is an owner credit. Overlapping invoices cover the same purchases and must not be added together.</p>
</div>
</body>
</html>
