<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $number }}</title>
<style>
body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#182b40;margin:24px}h1{font-size:24px;margin:0 0 8px}h2{font-size:15px;margin-top:28px}.muted{color:#627285;font-size:10px}table{width:100%;border-collapse:collapse;margin:16px 0}th,td{padding:10px 6px;border-bottom:1px solid #dce4ec;text-align:left}th{background:#edf3f7;font-size:10px}.money{text-align:right;white-space:nowrap}.brand{color:#087f89;font-weight:bold;letter-spacing:2px;margin-bottom:20px}.number{overflow-wrap:break-word;font-size:9px}
</style></head><body>
<div class="brand">ZO STREAM</div><h1>Owner settlement invoice</h1>
<div class="number">{{ $number }}</div>
<p><b>{{ $statement['content_title'] }}</b><br>Payee: {{ $statement['owner_name'] }}<br>
Sales period: {{ $statement['start'] }} to {{ $statement['end'] }} (Asia/Kolkata)<br>
Issued: {{ $statement['issued_at'] }} · {{ $statement['sales_count'] }} sale records</p>
<h2>Invoice at issue</h2>
<table><thead><tr><th>Currency</th><th class="money">Owner share</th><th class="money">Paid</th><th class="money">Balance</th><th>Status</th></tr></thead><tbody>
@forelse($statement['totals'] as $total)
<tr><td>{{ $total['currency'] }}</td><td class="money">{{ number_format($total['earned_cents']/100,2) }}</td><td class="money">{{ number_format($total['paid_cents']/100,2) }}</td><td class="money">{{ number_format($total['balance_cents']/100,2) }}</td><td>{{ $total['status'] }}</td></tr>
@empty<tr><td colspan="5">No owner earnings in this period.</td></tr>@endforelse
</tbody></table>
@if($live)
<h2>Current settlement status</h2>
@if(collect($live['totals'])->sum('review_count') > 0)<p>Original pricing needs review. Totals are provisional and payment is blocked for the affected period.</p>@endif
<p class="muted">Updated {{ now('Asia/Kolkata')->format('Y-m-d H:i') }} (India time). Later sales/refunds are shown as adjustments to the original invoice amount.</p>
<table><thead><tr><th>Currency</th><th class="money">Current owner share</th><th class="money">Paid</th><th class="money">Outstanding</th><th>Status</th></tr></thead><tbody>
@foreach($live['totals'] as $total)
<tr><td>{{ $total['currency'] }}</td><td class="money">{{ number_format($total['earned_cents']/100,2) }}</td><td class="money">{{ number_format($total['paid_cents']/100,2) }}</td><td class="money">{{ number_format($total['balance_cents']/100,2) }}</td><td>{{ $total['status'] }}</td></tr>
@endforeach
</tbody></table>
@endif
<h2>Payment history</h2>
<table><thead><tr><th>Paid on / payee</th><th>Method / reference</th><th class="money">Applied to this period</th></tr></thead><tbody>
@forelse($payments as $payment)
<tr><td>{{ $payment['paid_on'] }}<br>{{ $payment['owner_name'] }}</td><td>{{ strtoupper($payment['method']) }}<br>{{ $payment['reference'] ?: '—' }}</td><td class="money">{{ $payment['currency'] }} {{ number_format($payment['allocated_cents']/100,2) }}</td></tr>
@empty<tr><td colspan="3">No payments recorded.</td></tr>@endforelse
</tbody></table>
<p class="muted">Original invoice amounts are fixed at issue; the current settlement status is updated at download. Creating an invoice does not record a payment. Weekly and monthly invoices may cover the same sales and must not be added together. The original invoice remains unchanged; the current settlement section includes later payments and adjustments. Negative balances indicate an owner credit/overpayment.</p>
</body></html>
