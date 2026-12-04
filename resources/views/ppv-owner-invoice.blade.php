<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $number }}</title>
<style>
@page{margin:40px}body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#182b40}h1{font-size:24px;margin:0 0 8px}h2{font-size:14px;margin:26px 0 6px}.muted{color:#627285;font-size:10px;line-height:1.6}table{width:100%;border-collapse:collapse;margin:16px 0}th,td{padding:12px 7px;border-bottom:1px solid #dce4ec;text-align:left}th{background:#edf3f7;font-size:9px}.money{text-align:right;white-space:nowrap}.brand{color:#087f89;font-weight:bold;letter-spacing:2px;margin-bottom:22px}.number{overflow-wrap:break-word;font-size:9px}.coverage{background:#edf6f7;padding:18px;margin:24px 0}.label{font-size:9px;color:#627285;text-transform:uppercase;letter-spacing:1px}.dates{font-size:18px;font-weight:bold;margin:8px 0}.count{font-size:14px;margin-top:14px}.footer{margin-top:30px;border-top:1px solid #dce4ec;padding-top:12px}
</style></head><body>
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
@endphp
<div class="brand">ZO STREAM</div><h1>Owner settlement invoice</h1>
<div class="number">{{ $number }}</div>
<p style="line-height:1.8"><b>{{ $statement['content_title'] }}</b><br>Payee: {{ $statement['owner_name'] }}<br>
<span class="muted">Invoice issued: {{ $date($statement['issued_at']) }}</span></p>
<div class="coverage">
    <div class="label">Invoice covers PPV purchases from</div>
    <div class="dates">{{ $date($statement['start']) }} &ndash; {{ $date($statement['end']) }}</div>
    <div class="muted">Both dates included · {{ $statement['start'] }} 00:00:00 to {{ $statement['end'] }} 23:59:59 IST</div>
    <div class="count"><b>{{ number_format($count) }}</b> PPV purchases</div>
    @if($count !== $statement['sales_count'])<div class="muted">{{ number_format($statement['sales_count']) }} purchases at issue; count updated for adjustments.</div>@endif
</div>
<h2>Settlement summary</h2>
<p class="muted">{{ $live ? 'Payment status as of '.now($zone)->format('d M Y, H:i').' IST' : 'Payment status at invoice issue' }}</p>
@if(collect($current['totals'])->sum('issue_count') > 0)<p>Source payment data has an issue. Affected totals are incomplete.</p>@endif
<table><thead><tr><th>Currency</th><th class="money">Owner share</th><th class="money">Paid</th><th class="money">Outstanding</th><th>Status</th></tr></thead><tbody>
@forelse($current['totals'] as $total)
<tr><td>{{ $total['currency'] }}</td><td class="money">{{ number_format($total['earned_cents']/100,2) }}</td><td class="money">{{ number_format($total['paid_cents']/100,2) }}</td><td class="money">{{ number_format($total['balance_cents']/100,2) }}</td><td>{{ $total['status'] }}</td></tr>
@empty<tr><td colspan="5">No owner earnings in this period.</td></tr>@endforelse
</tbody></table>
@foreach($current['totals'] as $total)
@php($issuedAmount = $original->get($total['currency'])['earned_cents'] ?? 0)
@if($issuedAmount !== $total['earned_cents'])
<p class="muted">{{ $total['currency'] }} owner share at issue: {{ number_format($issuedAmount/100,2) }} · Adjustment: {{ number_format(($total['earned_cents']-$issuedAmount)/100,2) }}</p>
@endif
@endforeach
<p class="muted">{{ number_format($summary['count']) }} owner payment(s) applied to this period.@if($summary['last_paid_on']) Last payment: {{ $date($summary['last_paid_on']) }}.@endif</p>
<p class="muted footer">Purchase count excludes duplicate, refunded and non-purchase records. Original invoice amounts are preserved; this summary includes subsequent payments and adjustments for the covered dates. A negative outstanding amount is an owner credit. Overlapping invoices cover the same purchases and must not be added together.</p>
</body></html>
