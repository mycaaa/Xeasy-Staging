{{-- Point 111 part B (16 Dec 2026): print of one BTC payment instruction - the bills / advances behind the vendor row --}}
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $i->instruction_no }}</title>
<style>
    body { font-family: Arial, sans-serif; font-size: 12px; margin: 24px; color: #111; }
    h1 { font-size: 16px; margin: 0 0 4px; }
    table { border-collapse: collapse; width: 100%; margin-top: 12px; }
    th, td { border: 1px solid #999; padding: 4px 6px; vertical-align: top; }
    th { background: #eef2ff; text-align: left; }
    .r { text-align: right; } .muted { color: #555; }
    @media print { .np { display: none; } }
</style></head>
<body>
@php $inr = fn ($n) => number_format((float) $n, 2); @endphp
<button class="np" onclick="window.print()">Print</button>
<h1>BTC payment instruction {{ $i->instruction_no }}</h1>
<div>{{ $i->kind === 'invoice' ? 'Vendor invoices' : 'Vendor advance' }} · {{ $i->vendor_name }} ({{ $i->vendor_code ?: 'no vendor code' }})</div>
<div class="muted">Instructed {{ $i->instructed_on ? \Carbon\Carbon::parse($i->instructed_on)->format('d-m-Y') : '' }}@if ($i->instruction_ref) · ref {{ $i->instruction_ref }}@endif
    · status {{ \App\Services\Btc\BtcTreasury::STATUSES[$i->status] ?? $i->status }}@if ($i->utr_number) · UTR {{ $i->utr_number }} on {{ \Carbon\Carbon::parse($i->paid_on)->format('d-m-Y') }}@endif</div>
<table>
    <thead><tr><th>BTC ID</th><th>Employee</th><th>{{ $i->kind === 'invoice' ? 'Invoice no. / date' : 'Purpose' }}</th>
        @if ($i->kind === 'invoice')<th class="r">Invoice amount</th><th class="r">TDS</th><th class="r">Advance set off</th><th class="r">Paid before</th><th class="r">To pay</th>@else<th class="r">Advance approved</th>@endif</tr></thead>
    <tbody>
    @foreach ($cases as $c)
        <tr><td>{{ $c->case_no }}</td><td>{{ trim($c->emp_code.' '.$c->emp_name) }}</td>
            @if ($i->kind === 'invoice')
                <td>{{ $c->bill_no }} · {{ optional($c->bill_date)->format('d-m-Y') }}</td><td class="r">{{ $inr($c->bill_amount) }}</td><td class="r">{{ $inr($c->tds_amount) }}</td>
                <td class="r">{{ $inr($c->advance_adjusted) }}</td><td class="r">{{ $inr($c->paid_amount) }}</td><td class="r">{{ $inr((float) $c->net_payable - (float) $c->paid_amount) }}</td>
            @else
                <td>{{ $c->purpose }}</td><td class="r">{{ $inr(\App\Services\Btc\BtcTreasury::advanceDue($c)) }}</td>
            @endif
        </tr>
    @endforeach
    </tbody>
    <tfoot><tr><th colspan="{{ $i->kind === 'invoice' ? 7 : 3 }}" class="r">{{ $i->kind === 'advance' && (float) $i->tds > 0 ? 'Less TDS '.$inr($i->tds).' - ' : '' }}Instructed amount</th><th class="r">{{ $inr($i->amount) }}</th></tr></tfoot>
</table>
<div class="muted" style="margin-top:16px">Printed {{ now()->format('d-m-Y H:i') }} by {{ auth()->user()->name ?? '' }}</div>
</body></html>
