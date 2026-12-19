{{-- ODO-AUDIT-01 (18 Dec 2026, point 154): Odometer Audit & Exception Monitoring - phase 1 (read only) --}}
@extends('layouts.app')
@section('content')
@php
    $monthNames = [0 => 'Whole year', 4 => 'April', 5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December', 1 => 'January', 2 => 'February', 3 => 'March'];
    $q = fn (array $over = []) => route('odometer.audit', array_filter(array_merge(['company' => $company, 'month' => $month, 'emp' => $emp, 'type' => $type, 'risk' => $risk], $over), fn ($v) => $v !== null && $v !== ''));
    $riskClass = ['High' => 'bg-danger', 'Medium' => 'bg-warning text-dark', 'Low' => 'bg-secondary'];
@endphp
<style>
    .oa-card { border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; background: #fff; display: block; color: inherit; text-decoration: none; height: 100%; }
    .oa-card.on { border-color: #405189; box-shadow: 0 0 0 2px rgba(64,81,137,.15); }
    .oa-card .n { font-size: 22px; font-weight: 700; line-height: 1.1; }
    .oa-card .t { font-size: 12px; color: #6b7280; }
    .oa-table td, .oa-table th { font-size: 12px; vertical-align: top; }
    .oa-table td.det { min-width: 260px; white-space: normal; }
</style>
<div class="page-content"><div class="container-fluid">
    <div class="d-flex flex-wrap align-items-baseline gap-2 mb-2">
        <h5 class="mb-0"><i class="ri-shield-search-line"></i> Odometer Audit &amp; Exception Monitoring</h5>
        <span class="small text-muted">VNR and VVNR, financial year {{ $fy }}. Exceptions for review only: nothing is changed, blocked or deducted here.</span>
    </div>

    <form method="get" action="{{ route('odometer.audit') }}" class="row g-2 align-items-end mb-3">
        <div class="col-6 col-md-2">
            <label class="form-label small mb-0" for="oaCompany">Company</label>
            <select name="company" id="oaCompany" class="form-select form-select-sm">
                <option value="all" @selected($company === 'all')>All companies</option>
                <option value="1" @selected($company === '1')>VNR</option>
                <option value="11" @selected($company === '11')>VVNR</option>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-0" for="oaMonth">Bill month</label>
            <select name="month" id="oaMonth" class="form-select form-select-sm">
                @foreach ($monthNames as $m => $label)<option value="{{ $m }}" @selected($month === $m)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-0" for="oaEmp">Employee code</label>
            <input name="emp" id="oaEmp" value="{{ $emp }}" class="form-control form-control-sm" placeholder="e.g. 329 or V2278">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-0" for="oaType">Exception type</label>
            <select name="type" id="oaType" class="form-select form-select-sm">
                <option value="">All exceptions</option>
                @foreach ($types as $k => $label)<option value="{{ $k }}" @selected($type === $k)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="col-6 col-md-1">
            <label class="form-label small mb-0" for="oaRisk">Risk</label>
            <select name="risk" id="oaRisk" class="form-select form-select-sm">
                <option value="">All</option>
                @foreach (['High', 'Medium', 'Low'] as $rk)<option @selected($risk === $rk)>{{ $rk }}</option>@endforeach
            </select>
        </div>
        <div class="col-6 col-md-2 d-flex gap-1">
            <button class="btn btn-sm btn-primary flex-fill"><i class="ri-search-line"></i> Show</button>
            <a class="btn btn-sm btn-outline-secondary" href="{{ $q(['refresh' => 1, 'page' => 1]) }}" title="Run the checks again (results are kept for 10 minutes)"><i class="ri-refresh-line"></i></a>
            <a class="btn btn-sm btn-outline-success" href="{{ $q(['export' => 'csv']) }}" title="Download these exceptions (opens in Excel)"><i class="ri-file-excel-2-line"></i></a>
        </div>
    </form>
    @if ($empNotFound)<div class="alert alert-warning py-2 small">No employee with code "{{ $emp }}".</div>@endif

    <div class="row g-2 mb-3">
        @foreach ($types as $k => $label)
            <div class="col-6 col-md">
                <a class="oa-card {{ $type === $k ? 'on' : '' }}" href="{{ $q(['type' => $type === $k ? null : $k, 'page' => null]) }}">
                    <div class="n">{{ number_format($cards[$k]) }}</div>
                    <div class="t">{{ $label }}</div>
                </a>
            </div>
        @endforeach
    </div>

    <div class="card"><div class="card-body p-2">
        <div class="d-flex justify-content-between align-items-center mb-2 small">
            <span>{{ number_format($total) }} exception{{ $total === 1 ? '' : 's' }}{{ $type ? ' - '.$types[$type] : '' }}{{ $risk ? ' - '.$risk.' risk' : '' }}</span>
            @if ($pages > 1)
                <span>
                    @if ($page > 1)<a href="{{ $q(['page' => $page - 1]) }}">&lsaquo; Previous</a>@endif
                    <span class="mx-2">Page {{ $page }} of {{ $pages }}</span>
                    @if ($page < $pages)<a href="{{ $q(['page' => $page + 1]) }}">Next &rsaquo;</a>@endif
                </span>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered table-hover oa-table mb-0">
                <thead class="table-light"><tr>
                    <th>Audit ID</th><th>Exception</th><th>Risk</th><th>Employee</th><th>Company / Dept</th><th>Vehicle</th>
                    <th>Expense ID</th><th>Bill / Upload date</th><th>Readings (KM)</th><th>Matched claim</th><th>Details</th>
                </tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    @php $e = $names[$r['emp_id']] ?? ['code' => $r['emp_id'], 'name' => '', 'dept' => '']; $m = $r['m_emp_id'] ? ($names[$r['m_emp_id']] ?? ['code' => $r['m_emp_id'], 'name' => '']) : null; @endphp
                    <tr>
                        <td class="text-nowrap">{{ \App\Http\Controllers\admin\OdometerAuditController::auditId($r) }}</td>
                        <td>{{ $r['type_label'] }}</td>
                        <td><span class="badge {{ $riskClass[$r['risk']] ?? 'bg-secondary' }}">{{ $r['risk'] }}</span></td>
                        <td><a href="{{ url('employee/'.$r['emp_id']) }}" target="_blank" rel="noopener">{{ $e['code'] }}</a> {{ $e['name'] }}</td>
                        <td>{{ $r['company'] }}<br><span class="text-muted">{{ $e['dept'] }}</span></td>
                        <td>{{ $r['vehicle'] ?: '—' }}</td>
                        <td>{{ $r['exp_id'] }}<br><span class="text-muted">{{ $r['status'] }}</span></td>
                        <td class="text-nowrap">{{ \Carbon\Carbon::parse($r['bill_date'])->format('d-m-Y') }}<br><span class="text-muted">{{ $r['upload_date'] ? \Carbon\Carbon::parse($r['upload_date'])->format('d-m-Y') : '' }}</span></td>
                        <td class="text-nowrap">{{ $r['opening'] }} - {{ $r['closing'] }}<br><span class="text-muted">{{ $r['km'] }} km</span></td>
                        <td>@if ($r['m_exp_id']){{ $r['m_company'] }} {{ $r['m_exp_id'] }}<br><span class="text-muted">{{ $m ? $m['code'].' '.$m['name'] : '' }} · {{ $r['m_bill_date'] ? \Carbon\Carbon::parse($r['m_bill_date'])->format('d-m-Y') : '' }} · {{ $r['m_readings'] }}</span>@else — @endif</td>
                        <td class="det">{{ $r['detail'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="text-center text-muted py-4">No exceptions with these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div></div>
    <p class="small text-muted mt-2 mb-0">
        Checks: same opening and closing reading on two claims (not the same employee on the same day); the same stored photo file on two claims;
        km overlapping the employee's previous trip on the same vehicle; opening below the previous closing or more than {{ \App\Services\Odometer\OdometerAudit::SEQ_JUMP }} km above it;
        the reading read from the photo more than {{ \App\Services\Odometer\OdometerAudit::OCR_TOLERANCE }} km from the one claimed. Next phase: photo content
        (the same picture under another name, cropped / resized / rotated copies, photo date).
    </p>
</div></div>
@endsection
