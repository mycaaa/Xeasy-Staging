{{-- Point 111 part B (16 Dec 2026): BTC Treasury - Instructed Payment List, laid out as the Employee Expense Treasury
     screen (treasury/instructed): Verify Payments, Export Status filter, Refresh, Payment Export, one row per vendor and
     payment instruction, Print of the bills behind it, Export Status. Vendor invoices and vendor advances in two lists. --}}
@extends('layouts.app')
@section('content')
@php
    $inr = fn ($n) => number_format((float) $n, 2);
    $tone = ['instructed' => '', 'exported' => 'color:green', 'unsettled' => 'color:#c2410c', 'paid' => 'color:#1d4ed8', 'cancelled' => 'color:#6b7280'];
@endphp
<div class="page-content"><div class="container-fluid xe-screen btc-ui">
    @include('admin.btc.pages._nav', ['title' => $title, 'icon' => $icon, 'sub' => $sub])
    <style>
        .bti-table th { font-size: 11px; vertical-align: middle; background: #dde6ff; color: #1e3a8a; text-align: center; }
        .bti-table td { font-size: 11px; vertical-align: middle; }
        .bti-tabs a { font-size: 13px; }
    </style>
    <div class="d-flex gap-2 mb-2 bti-tabs">
        <a class="btn btn-sm {{ $kind === 'invoice' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('btc.treasury.instructed', ['kind' => 'invoice']) }}">Vendor invoices</a>
        <a class="btn btn-sm {{ $kind === 'advance' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('btc.treasury.instructed', ['kind' => 'advance']) }}">Vendor advances</a>
        <a class="btn btn-sm btn-link ms-auto" href="{{ route('btc.treasury') }}">Bill-wise Treasury (hold, paid, Focus JV files)</a>
    </div>
    <section class="xe-section"><div class="p-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <div class="d-flex align-items-center gap-2"><b style="font-size:16px">Instructed Payment List</b>
                @if ($canPay)
                    <form method="post" action="{{ route('btc.treasury.instructed.verify') }}" onsubmit="return confirm('Verify the exported payments with the bank?')">@csrf
                        <button class="btn btn-sm btn-info text-white"><i class="ri-checkbox-circle-line"></i> Verify Payments</button></form>
                @endif
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <form method="get" action="{{ route('btc.treasury.instructed') }}" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="kind" value="{{ $kind }}">
                    <span class="small">Export Status :</span>
                    <select name="export_filter" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                        @foreach (['instructed' => 'Not Exported', 'exported' => 'Exported', 'unsettled' => 'Unsettled', 'paid' => 'Paid', 'all' => 'All'] as $k => $l)
                            <option value="{{ $k }}" @selected(($status === '' ? 'all' : $status) === $k)>{{ $l }}@if ($k !== 'all' && isset($counts[$k])) ({{ $counts[$k]->n }})@endif</option>
                        @endforeach
                    </select>
                    <input name="q" value="{{ request('q') }}" class="form-control form-control-sm" style="width:180px" placeholder="Vendor, instruction, UTR">
                </form>
                <a class="btn btn-sm btn-primary" href="javascript:location.reload(true)"><i class="ri-refresh-line"></i> Refresh</a>
                @if ($canPay)
                    <form method="post" action="{{ route('btc.treasury.instructed.export') }}" id="btiExport" onsubmit="return confirm('Generate the payment export for the instructions not yet exported?')">@csrf
                        <input type="hidden" name="kind" value="{{ $kind }}">
                        <button class="btn btn-sm btn-success"><i class="ri-file-excel-2-line"></i> Payment Export</button></form>
                @endif
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-bordered bti-table mb-2">
                <thead><tr>
                    <th>S.No</th><th>Vendor</th><th>Vendor Code</th><th>Instruction No.</th><th>{{ $kind === 'invoice' ? 'Bills' : 'Advances' }}</th>
                    @if ($kind === 'advance')<th>TDS on advance</th>@endif
                    <th>Instructed Amount</th><th>Instructed Date</th><th>Print</th><th>Export Status</th><th>Payment / UTR</th>
                </tr></thead>
                <tbody>
                @forelse ($rows as $n => $r)
                    <tr>
                        <td class="text-center">{{ $rows->firstItem() + $n }}</td>
                        <td>{{ $r->vendor_name }}</td>
                        <td class="text-center">{{ $r->vendor_code ?: '-' }}</td>
                        <td class="text-center">{{ $r->instruction_no }}@if ($r->instruction_ref)<div class="text-muted">ref {{ $r->instruction_ref }}</div>@endif</td>
                        <td class="text-center">{{ $r->cases_count }}</td>
                        @if ($kind === 'advance')
                            <td class="text-center">
                                @if ($canPay && $r->status === 'instructed')
                                    <form method="post" action="{{ route('btc.treasury.instructed.tds') }}" class="d-flex gap-1 justify-content-center">@csrf<input type="hidden" name="id" value="{{ $r->id }}">
                                        <input name="tds" type="number" step="0.01" min="0" value="{{ (float) $r->tds }}" class="form-control form-control-sm" style="width:90px"><button class="btn btn-sm btn-outline-secondary py-0">Save</button></form>
                                @else {{ $inr($r->tds) }} @endif
                            </td>
                        @endif
                        <td class="text-end"><strong>{{ $inr($r->amount) }}</strong></td>
                        <td class="text-center">{{ $r->instructed_on ? \Carbon\Carbon::parse($r->instructed_on)->format('d-m-Y') : '' }}</td>
                        <td class="text-center"><a href="{{ route('btc.treasury.instructed.print', $r->id) }}" target="_blank" rel="noopener">Print</a></td>
                        <td class="text-center" style="{{ $tone[$r->status] ?? '' }}">{{ $r->status === 'instructed' ? '' : ($statuses[$r->status] ?? $r->status) }}
                            @if ($r->exported_at)<div class="text-muted">{{ \Carbon\Carbon::parse($r->exported_at)->format('d-m-Y H:i') }}</div>@endif</td>
                        <td>
                            @if ($r->status === 'paid')
                                UTR {{ $r->utr_number }} · {{ $r->paid_on ? \Carbon\Carbon::parse($r->paid_on)->format('d-m-Y') : '' }}<div class="text-muted">{{ $r->verified_by }}</div>
                            @elseif (in_array($r->status, ['exported', 'unsettled'], true))
                                @if ($r->unsettled_reason)<div class="text-danger mb-1">{{ $r->unsettled_reason }}</div>@endif
                                @if ($canPay)
                                    <form method="post" action="{{ route('btc.treasury.instructed.settle') }}" class="d-flex flex-wrap gap-1" onsubmit="return confirm('Record {{ $r->instruction_no }} paid with this UTR?')">@csrf<input type="hidden" name="id" value="{{ $r->id }}">
                                        <input name="utr" maxlength="40" class="form-control form-control-sm" style="width:130px" placeholder="UTR" required>
                                        <input name="paid_on" type="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="form-control form-control-sm" style="width:130px" required>
                                        <button class="btn btn-sm btn-outline-primary py-0">Update UTR</button></form>
                                @endif
                            @elseif ($r->status === 'cancelled')
                                <span class="text-muted">Nothing left to pay (bills on hold, returned or paid)</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $kind === 'advance' ? 11 : 10 }}" class="text-center p-4">No instructed payment records found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $rows->links() }}
        <div class="small text-muted mt-2">Finance's payment instructions come here grouped by vendor and day. Payment Export gives the Focus payment import file (the employee payment format, with the vendor's account) and marks the rows Exported. After the bank payment, Verify Payments checks the exported rows with the bank: matched rows are recorded paid with their UTR on every bill; the rest are Unsettled with the reason, and can be settled with the UTR by hand.</div>
    </div></section>
</div></div>
<script>
    document.getElementById('btiExport')?.addEventListener('submit', () => setTimeout(() => location.reload(), 4000));
</script>
@endsection
