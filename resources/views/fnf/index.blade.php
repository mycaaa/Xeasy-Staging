{{-- FNF-01 (20 Nov 2026, tracker tab "FNF_Xeasy 20 Nov", sections 7-8): FNF - employee-wise Finance clearance.
     FNF-PRE-01 (1 Dec 2026, testing point 53): Pre-Finance clearance tab (LWD crossed, HR clearance pending).
     FNF-FILTER-01 (1 Dec 2026, testing point 52): collapsible filter panel above the table. --}}
@extends('layouts.app')
@section('content')
@php
    $inr = fn ($n) => number_format((float) $n, 2);
    $dmy = fn ($d) => $d ? date('d-m-Y', strtotime($d)) : '-';
    $sel = fn ($k) => array_map('strval', (array) request($k, []));
    $stTone = ['not_started' => 'fnf-st-grey', 'in_progress' => 'fnf-st-blue', 'expense_pending' => 'fnf-st-amber', 'ledger_pending' => 'fnf-st-amber', 'ready' => 'fnf-st-green', 'cleared' => 'fnf-st-green'];
    $fuLabel = ['overdue' => 'Overdue', 'today' => 'Due today', 'upcoming' => 'Upcoming', 'none' => 'No follow-up set'];
    // filters beyond the four always shown: open "More filters" when one of them is in use
    $moreKeys = ['loc', 'rm', 'resign_from', 'resign_to', 'hrc_from', 'hrc_to', 'fc_from', 'fc_to', 'days_min', 'days_max', 'sub', 'appr', 'ledger', 'exec', 'fu'];
    $moreUsed = collect($moreKeys)->contains(fn ($k) => filled(request($k)));
    $anyFilter = $moreUsed || collect(['q', 'dept', 'lwd_from', 'lwd_to', 'fstatus'])->contains(fn ($k) => filled(request($k)));
    $nChecks = count($checklist);
@endphp
<style>
    .fnf-num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .fnf-pay { color: #047857; } .fnf-rec { color: #b91c1c; }
    .fnf-work td, .fnf-work th { padding: 4px 8px; font-size: 13px; }
    .fnf-work tr.tot td { font-weight: 600; border-top: 2px solid #cbd5e1; }
    /* filter panel (point 52) */
    .fnf-filters { border: 1px solid #e2e8f0; border-radius: 12px; background: #fbfcfe; margin-bottom: 12px; }
    .fnf-filters > summary { list-style: none; cursor: pointer; display: flex; align-items: center; gap: 8px; padding: 9px 14px; font-weight: 600; color: #1e293b; }
    .fnf-filters > summary::-webkit-details-marker { display: none; }
    .fnf-filters > summary .ri-arrow-down-s-line { transition: transform .15s; margin-left: auto; }
    .fnf-filters[open] > summary .ri-arrow-down-s-line { transform: rotate(180deg); }
    .fnf-filters .fnf-fbody { padding: 4px 14px 12px; border-top: 1px solid #eef2f7; }
    .fnf-fgrid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px 14px; margin-top: 8px; }
    .fnf-fgrid label.fl { display: block; font-size: 12px; color: #64748b; margin-bottom: 3px; }
    .fnf-range { display: flex; gap: 6px; align-items: center; } .fnf-range input { min-width: 0; }
    .fnf-range span { color: #94a3b8; font-size: 12px; }
    .fnf-check-dd .dropdown-menu { max-height: 280px; overflow: auto; min-width: 240px; padding: 6px 10px; }
    .fnf-check-dd .dropdown-toggle { width: 100%; text-align: left; display: flex; justify-content: space-between; align-items: center; background: #fff; border: 1px solid #ced4da; color: #334155; }
    .fnf-fbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 12px; }
    .fnf-chip { display: inline-flex; align-items: center; gap: 4px; background: #eef2ff; color: #3730a3; border-radius: 999px; padding: 2px 10px; font-size: 12px; }
    /* status pills */
    .fnf-st { display: inline-block; border-radius: 999px; padding: 2px 9px; font-size: 12px; font-weight: 600; white-space: nowrap; }
    .fnf-st-grey { background: #f1f5f9; color: #475569; } .fnf-st-blue { background: #dbeafe; color: #1e40af; }
    .fnf-st-amber { background: #fef3c7; color: #92400e; } .fnf-st-green { background: #dcfce7; color: #166534; }
    .fnf-fu-overdue { color: #b91c1c; font-weight: 600; } .fnf-fu-today { color: #b45309; font-weight: 600; }
    /* Pre-Finance summary (point 53) */
    .fnf-sum { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 12px; }
    .fnf-sum a { display: block; border: 1px solid #e2e8f0; border-radius: 12px; padding: 10px 12px; background: #fff; text-decoration: none; color: #334155; }
    .fnf-sum a:hover { border-color: #93c5fd; }
    .fnf-sum b { display: block; font-size: 1.35rem; font-variant-numeric: tabular-nums; color: #0f172a; }
    .fnf-sum span { font-size: 12px; line-height: 1.3; display: block; }
    .fnf-sum a.warn b { color: #b91c1c; } .fnf-sum a.good b { color: #047857; }
    /* table */
    .fnf-table th { font-size: 12px; color: #475569; white-space: nowrap; vertical-align: bottom; background: #f8fafc; }
    .fnf-table td { font-size: 13px; }
    .fnf-table .sticky-col { position: sticky; left: 0; background: #fff; z-index: 1; min-width: 210px; }
    .fnf-table thead .sticky-col { background: #f8fafc; z-index: 2; }
    .fnf-bar { height: 5px; border-radius: 3px; background: #e2e8f0; overflow: hidden; width: 70px; display: inline-block; vertical-align: middle; }
    .fnf-bar i { display: block; height: 100%; background: #16a34a; }
    .fnf-pre-panel { border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px; background: #fbfcfe; }
    .fnf-pre-panel .form-check { margin-bottom: 2px; font-size: 13px; }
    .fnf-fu-list { max-height: 220px; overflow: auto; font-size: 13px; }
    /* 6 Dec: the action button stays in view when the table scrolls sideways */
    .fnf-table th:last-child, .fnf-table td:last-child { position: sticky; right: 0; background: #fff; box-shadow: -6px 0 8px -6px rgba(15,23,42,.18); z-index: 1; }
    .fnf-table thead th:last-child { background: var(--bs-table-bg, #fff); }
    .fnf-fu-list > div { border-left: 3px solid #cbd5e1; padding: 2px 8px; margin-bottom: 6px; }
</style>
<div class="page-content"><div class="container-fluid xe-screen">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h4 class="mb-0 me-auto"><i class="ri-user-unfollow-line me-1"></i>FNF - Finance clearance</h4>
        <a class="xe-btn xe-btn-plain" href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}"><i class="ri-file-excel-2-line"></i>Excel (CSV)</a>
    </div>
    @if ($tab === 'pre')
        <p class="text-muted small mb-2">Employees whose last working day has passed while HR clearance in ESS is still pending (resignations withdrawn or cancelled are left out; last {{ $lookback }} days). Finance can start the working here: follow up expenses, reconcile the ledger, check advances and holds. When HR clears the employee, they move to Pending Finance clearance with everything recorded here.</p>
    @else
        <p class="text-muted small mb-2">Final balance = expense / payment due (payment hold + eligible expenses) - ledger balance held by the employee (advance, imprest) + HR recovery / payment. Positive: pay the employee; negative: recover.</p>
    @endif
    @unless ($hrTable)
        <div class="alert alert-warning py-2 small">The ESS separation table (HRIMS hrm_employee_separation) is not on this server, so HR clearance cannot be checked here: separated employees are listed instead (on this server the same person can show on both Pre-Finance and Pending).</div>
    @endunless
    @unless ($preReady)
        <div class="alert alert-info py-2 small">The Pre-Finance clearance tab needs the database update: Admin &gt; DB setup (change 0040).</div>
    @endunless

    <div class="xe-seg mb-2">
        @if ($preReady)
            <a href="{{ route('fnf.index', ['tab' => 'pre']) }}" class="{{ $tab === 'pre' ? 'active' : '' }}">Pre-Finance clearance (LWD crossed) <span class="badge bg-light text-dark">{{ $counts['pre'] }}</span></a>
        @endif
        <a href="{{ route('fnf.index', ['tab' => 'pending']) }}" class="{{ $tab === 'pending' ? 'active' : '' }}">Pending Finance clearance <span class="badge bg-light text-dark">{{ $counts['pending'] }}</span></a>
        <a href="{{ route('fnf.index', ['tab' => 'cleared']) }}" class="{{ $tab === 'cleared' ? 'active' : '' }}">Finance clearance done <span class="badge bg-light text-dark">{{ $counts['cleared'] }}</span></a>
    </div>

    {{-- point 52: filters above the table, collapsible --}}
    <details class="fnf-filters" id="fnfFilters" {{ $anyFilter ? 'open' : '' }}>
        <summary><i class="ri-filter-3-line"></i>Filters
            @if ($anyFilter)<span class="fnf-chip">{{ count($rows) }} shown</span>@endif
            <i class="ri-arrow-down-s-line"></i></summary>
        <form method="get" action="{{ route('fnf.index') }}" class="fnf-fbody" id="fnfFilterForm">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <div class="fnf-fgrid">
                <div><label class="fl" for="fq">Employee</label><input id="fq" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Code or name"></div>
                <div><span class="fl d-block small text-muted mb-1">Department</span>
                    @include('fnf.partials.check-dd', ['name' => 'dept', 'items' => array_combine($options['dept'], $options['dept']), 'chosen' => $sel('dept'), 'all' => 'All departments'])</div>
                <div><span class="fl d-block small text-muted mb-1">Last working day</span>
                    <div class="fnf-range"><input type="date" name="lwd_from" value="{{ request('lwd_from') }}" class="form-control form-control-sm" aria-label="Last working day from"><span>to</span><input type="date" name="lwd_to" value="{{ request('lwd_to') }}" class="form-control form-control-sm" aria-label="Last working day to"></div></div>
                <div><span class="fl d-block small text-muted mb-1">Finance status</span>
                    @include('fnf.partials.check-dd', ['name' => 'fstatus', 'items' => $tab === 'cleared' ? ['cleared' => $statuses['cleared']] : array_diff_key($statuses, ['cleared' => 1]), 'chosen' => $sel('fstatus'), 'all' => 'All statuses'])</div>
            </div>
            <div id="fnfMore" class="{{ $moreUsed ? '' : 'd-none' }}">
                <div class="fnf-fgrid">
                    <div><span class="fl d-block small text-muted mb-1">Location</span>
                        @include('fnf.partials.check-dd', ['name' => 'loc', 'items' => array_combine($options['loc'], $options['loc']), 'chosen' => $sel('loc'), 'all' => 'All locations'])</div>
                    <div><span class="fl d-block small text-muted mb-1">Reporting manager</span>
                        @include('fnf.partials.check-dd', ['name' => 'rm', 'items' => $options['rm'], 'chosen' => $sel('rm'), 'all' => 'All managers'])</div>
                    <div><span class="fl d-block small text-muted mb-1">Resignation date</span>
                        <div class="fnf-range"><input type="date" name="resign_from" value="{{ request('resign_from') }}" class="form-control form-control-sm" aria-label="Resignation date from"><span>to</span><input type="date" name="resign_to" value="{{ request('resign_to') }}" class="form-control form-control-sm" aria-label="Resignation date to"></div></div>
                    <div><span class="fl d-block small text-muted mb-1">Days since last working day</span>
                        <div class="fnf-range"><input type="number" min="0" name="days_min" value="{{ request('days_min') }}" class="form-control form-control-sm" placeholder="Min" aria-label="Days since LWD, minimum"><span>to</span><input type="number" min="0" name="days_max" value="{{ request('days_max') }}" class="form-control form-control-sm" placeholder="Max" aria-label="Days since LWD, maximum"></div></div>
                    @if ($tab !== 'pre')
                        <div><span class="fl d-block small text-muted mb-1">HR clearance date</span>
                            <div class="fnf-range"><input type="date" name="hrc_from" value="{{ request('hrc_from') }}" class="form-control form-control-sm" aria-label="HR clearance date from"><span>to</span><input type="date" name="hrc_to" value="{{ request('hrc_to') }}" class="form-control form-control-sm" aria-label="HR clearance date to"></div></div>
                    @endif
                    @if ($tab === 'cleared')
                        <div><span class="fl d-block small text-muted mb-1">Finance clearance date</span>
                            <div class="fnf-range"><input type="date" name="fc_from" value="{{ request('fc_from') }}" class="form-control form-control-sm" aria-label="Finance clearance date from"><span>to</span><input type="date" name="fc_to" value="{{ request('fc_to') }}" class="form-control form-control-sm" aria-label="Finance clearance date to"></div></div>
                    @endif
                    @if ($tab === 'pre')
                        <div><label class="fl" for="fsub">Expense submission</label><select id="fsub" name="sub" class="form-select form-select-sm"><option value="">All</option><option value="pending" @selected(request('sub') === 'pending')>Months not submitted</option><option value="done" @selected(request('sub') === 'done')>All submitted</option></select></div>
                        <div><label class="fl" for="fappr">Expense approval</label><select id="fappr" name="appr" class="form-select form-select-sm"><option value="">All</option><option value="pending" @selected(request('appr') === 'pending')>Awaiting approval / verification</option><option value="done" @selected(request('appr') === 'done')>Nothing awaiting</option></select></div>
                        <div><label class="fl" for="fledger">Ledger reconciliation</label><select id="fledger" name="ledger" class="form-select form-select-sm"><option value="">All</option><option value="pending" @selected(request('ledger') === 'pending')>Pending</option><option value="done" @selected(request('ledger') === 'done')>Done</option></select></div>
                        <div><label class="fl">HR clearance status</label><input class="form-control form-control-sm" value="Pending (all on this tab)" disabled aria-label="HR clearance status"></div>
                    @endif
                    @if ($preReady)
                        <div><label class="fl" for="fexec">Assigned executive</label><select id="fexec" name="exec" class="form-select form-select-sm"><option value="">All</option><option value="none" @selected(request('exec') === 'none')>Not assigned</option>
                            @foreach ($execs as $id => $nm)<option value="{{ $id }}" @selected((string) request('exec') === (string) $id)>{{ $nm }}</option>@endforeach</select></div>
                        <div><label class="fl" for="ffu">Follow-up</label><select id="ffu" name="fu" class="form-select form-select-sm"><option value="">All</option>
                            @foreach ($fuLabel as $k => $l)<option value="{{ $k }}" @selected(request('fu') === $k)>{{ $l }}</option>@endforeach</select></div>
                    @endif
                </div>
            </div>
            <div class="fnf-fbar">
                <button type="submit" class="xe-btn xe-btn-main"><i class="ri-check-line"></i>Apply filters</button>
                <a href="{{ route('fnf.index', ['tab' => $tab]) }}" class="xe-btn xe-btn-plain"><i class="ri-refresh-line"></i>Reset filters</a>
                <button type="button" class="xe-btn xe-btn-plain" id="fnfMoreBtn" aria-expanded="{{ $moreUsed ? 'true' : 'false' }}" aria-controls="fnfMore"><i class="ri-equalizer-line"></i><span>{{ $moreUsed ? 'Fewer filters' : 'More filters' }}</span></button>
                <button type="button" class="xe-btn xe-btn-plain" id="fnfSaveView"><i class="ri-bookmark-line"></i>Save filter view</button>
                <a href="#" class="xe-btn xe-btn-plain d-none" id="fnfOpenView"><i class="ri-bookmark-fill"></i>My saved view</a>
            </div>
        </form>
    </details>

    @if ($tab === 'pre' && $summary)
        {{-- point 53: summary counts; each opens the matching list --}}
        @php $u = fn ($p) => route('fnf.index', ['tab' => 'pre'] + $p); @endphp
        <div class="fnf-sum">
            <a href="{{ $u([]) }}"><b>{{ $summary['total'] }}</b><span>LWD crossed, HR clearance pending</span></a>
            <a href="{{ $u(['sub' => 'pending']) }}" class="{{ $summary['sub'] ? 'warn' : '' }}"><b>{{ $summary['sub'] }}</b><span>With expenses not submitted</span></a>
            <a href="{{ $u(['appr' => 'pending']) }}" class="{{ $summary['appr'] ? 'warn' : '' }}"><b>{{ $summary['appr'] }}</b><span>With expenses awaiting approval / verification</span></a>
            <a href="{{ $u(['ledger' => 'pending']) }}"><b>{{ $summary['ledger'] }}</b><span>Ledger reconciliation pending</span></a>
            <a href="{{ $u(['fu' => 'overdue']) }}" class="{{ $summary['overdue'] ? 'warn' : '' }}"><b>{{ $summary['overdue'] }}</b><span>Follow-ups overdue</span></a>
            <a href="{{ $u(['fstatus' => ['ready']]) }}" class="good"><b>{{ $summary['ready'] }}</b><span>Ready for final Finance clearance</span></a>
        </div>
        @if ($summary['filtered'])<p class="small text-muted mt-n2 mb-2">Counts other than the first are for the employees shown with the current filters.</p>@endif
    @endif

    <section class="xe-section"><div class="table-responsive">
        <table class="table table-sm table-hover mb-0 align-middle fnf-table">
            @if ($tab === 'pre')
                <thead><tr>
                    <th class="sticky-col">Employee</th><th>Last working day</th><th class="fnf-num">Days since LWD</th>
                    <th class="fnf-num">Ledger balance (held)</th><th class="fnf-num">Payment hold</th><th class="fnf-num">Eligible expense</th>
                    <th>Pending expenses</th><th>Reconciliation</th><th>Finance status</th><th>Executive</th>
                    <th>Last follow-up</th><th>Next follow-up</th><th class="fnf-num">Follow-ups</th><th>Latest remark</th><th></th>
                </tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    @php($w = $r['w'])
                    @php($s = $r['s'])
                    @php($done = count($r['check']))
                    <tr>
                        <td class="sticky-col"><span class="fw-semibold">{{ $r['e']->EmpCode }}</span> {{ $r['e']->name }}
                            <div class="small text-muted">{{ $r['e']->department_name }}{{ $r['e']->location ? ' · '.$r['e']->location : '' }}</div>
                            @if ($r['e']->rm_name)<div class="small text-muted">Manager: {{ $r['e']->rm_name }}</div>@endif</td>
                        <td class="text-nowrap">{{ $dmy($r['e']->lwd) }}@if ($r['e']->resigned)<div class="small text-muted">resigned {{ $dmy($r['e']->resigned) }}</div>@endif</td>
                        <td class="fnf-num">{{ $r['days'] ?? '-' }}</td>
                        <td class="fnf-num">{{ $inr($w['ledger_balance']) }}</td>
                        <td class="fnf-num">{{ $inr($w['hold_amount']) }}</td>
                        <td class="fnf-num">{{ $inr($w['expense_current'] + $w['expense_previous'] + $w['expense_other']) }}</td>
                        <td class="small text-nowrap">
                            @if ($r['sub_pending'] || $r['appr_pending'])
                                @if ($r['sub_pending'])<div class="text-danger">{{ $r['sub_pending'] }} month(s) not submitted</div>@endif
                                @if ($r['appr_pending'])<div class="text-warning-emphasis">{{ $r['appr_pending'] }} awaiting approval / verification</div>@endif
                                @if ($r['pending_amount'] > 0)<div class="text-muted">Rs {{ $inr($r['pending_amount']) }} claimed</div>@endif
                            @else <span class="text-success">Nothing pending</span>@endif
                        </td>
                        <td class="small text-nowrap">Ledger: {!! isset($r['check']['ledger_recon']) ? '<span class="text-success">done</span>' : '<span class="text-danger">pending</span>' !!}
                            <div title="{{ $done }} of {{ $nChecks }} checklist items done"><span class="fnf-bar"><i style="width: {{ $nChecks ? round($done * 100 / $nChecks) : 0 }}%"></i></span> {{ $done }}/{{ $nChecks }}</div></td>
                        <td><span class="fnf-st {{ $stTone[$r['fstatus']] ?? 'fnf-st-grey' }}">{{ $statuses[$r['fstatus']] ?? $r['fstatus'] }}</span></td>
                        <td class="small">{{ $r['exec'] ?? '-' }}</td>
                        <td class="text-nowrap small">{{ $dmy($s->last_followup_at ?? null) }}</td>
                        <td class="text-nowrap small fnf-fu-{{ $r['fu'] }}">{{ $dmy($s->next_followup_date ?? null) }}@if ($r['fu'] === 'overdue')<div>overdue</div>@endif</td>
                        <td class="fnf-num">{{ (int) ($s->followup_count ?? 0) }}</td>
                        <td class="small" style="max-width:220px">{{ \Illuminate\Support\Str::limit($s->last_followup_note ?? '', 90) ?: '-' }}</td>
                        <td><button type="button" class="xe-btn xe-btn-plain" data-fnf="{{ $r['e']->EmployeeID }}">Working</button></td>
                    </tr>
                @empty
                    <tr><td colspan="15" class="text-center text-muted py-4">{{ $anyFilter ? 'No employee matches these filters.' : 'No employee has crossed the last working day with HR clearance pending.' }}</td></tr>
                @endforelse
                </tbody>
            @else
                <thead><tr><th class="sticky-col">Employee</th><th>Last working day</th><th>HR clearance</th>@if ($tab === 'cleared')<th>Finance clearance date</th>@endif<th class="fnf-num">Ledger balance (held)</th><th class="fnf-num">Payment hold</th><th class="fnf-num">Eligible expense</th><th class="fnf-num">Expense balance</th><th class="fnf-num">HR recovery / payment</th><th class="fnf-num">Final balance</th><th>Finance status</th>@if ($preReady)<th>Executive</th>@endif<th></th></tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    @php($w = $r['w'])
                    <tr>
                        <td class="sticky-col"><span class="fw-semibold">{{ $r['e']->EmpCode }}</span> {{ $r['e']->name }}<div class="small text-muted">{{ $r['e']->department_name }}{{ $r['e']->location ? ' · '.$r['e']->location : '' }}@if ($r['e']->resigned) · resigned {{ $dmy($r['e']->resigned) }}@endif</div></td>
                        <td class="text-nowrap">{{ $dmy($r['e']->lwd) }}</td>
                        <td class="text-nowrap small">{{ $r['e']->hr_clear_date ? $dmy($r['e']->hr_clear_date) : 'Done' }}</td>
                        @if ($tab === 'cleared')
                            <td class="text-nowrap small">{{ ! empty($r['fc_date']) ? $dmy($r['fc_date']) : (! empty($w['ess']) ? 'In ESS (date not kept)' : '-') }}</td>
                        @endif
                        @if (! empty($w['ess']))
                            <td colspan="6" class="small text-muted">Cleared by Accounts in ESS (no F&amp;F working in Xeasy)</td>
                            <td><span class="fnf-st fnf-st-green">Finance clearance done</span></td>
                            @if ($preReady)<td></td>@endif<td></td>
                        @else
                        <td class="fnf-num">{{ $inr($w['ledger_balance']) }}</td>
                        <td class="fnf-num">{{ $inr($w['hold_amount']) }}</td>
                        <td class="fnf-num">{{ $inr($w['expense_current'] + $w['expense_previous'] + $w['expense_other']) }}@if ($w['waiting'] > 0)<div class="small text-warning">{{ $inr($w['waiting']) }} awaiting hard copy</div>@endif</td>
                        <td class="fnf-num">{{ $inr($w['expense_total']) }}</td>
                        <td class="fnf-num">{{ $r['hr'] ? $inr($r['hr']) : '-' }}</td>
                        <td class="fnf-num fw-semibold {{ $r['final'] >= 0 ? 'fnf-pay' : 'fnf-rec' }}">{{ $r['final'] >= 0 ? 'Pay' : 'Recover' }} {{ $inr(abs($r['final'])) }}</td>
                        <td><span class="fnf-st {{ $stTone[$r['fstatus']] ?? 'fnf-st-grey' }}">{{ $statuses[$r['fstatus']] ?? $r['fstatus'] }}</span>@if ($r['fstatus'] === 'cleared' && !empty($r['s']->cleared_at))<div class="small text-muted">{{ $dmy($r['s']->cleared_at) }}</div>@endif</td>
                        @if ($preReady)<td class="small">{{ $r['exec'] ?? '-' }}</td>@endif
                        <td><button type="button" class="xe-btn xe-btn-plain" data-fnf="{{ $r['e']->EmployeeID }}">Working</button></td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="13" class="text-center text-muted py-4">{{ $anyFilter ? 'No employee matches these filters.' : ($tab === 'pending' ? 'No employee is waiting for Finance clearance.' : 'No Finance clearance done yet.') }}</td></tr>
                @endforelse
                </tbody>
            @endif
        </table>
    </div></section>
</div></div>

<div class="modal fade" id="fnfModal" tabindex="-1" aria-labelledby="fnfTitle">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" style="max-width:96vw"><div class="modal-content">
        <div class="modal-header py-2"><h6 class="modal-title" id="fnfTitle">FNF working</h6><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body" id="fnfBody"></div>
    </div></div>
</div>
@endsection
@push('scripts')
<script>
$(function () {
    const CSRF = $('meta[name="csrf-token"]').attr('content');
    const esc = s => $('<div>').text(s ?? '').html();
    const fmt = n => Number(n || 0).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const d = s => s && s > '2000-01-01' ? String(s).substring(0, 10).split('-').reverse().join('-') : '-';
    const STATUSES = @json($statuses);
    const CHECKLIST = @json($checklist);
    const EXECS = @json((object) $execs);

    // point 52: More filters, saved view (kept in this browser only)
    $('#fnfMoreBtn').on('click', function () {
        const open = $('#fnfMore').toggleClass('d-none').is(':visible');
        $(this).attr('aria-expanded', open ? 'true' : 'false').find('span').text(open ? 'Fewer filters' : 'More filters');
    });
    const VIEW_KEY = 'xeasy.fnf.filterView';
    const readView = () => { try { return localStorage.getItem(VIEW_KEY); } catch (e) { return null; } };
    if (readView()) { $('#fnfOpenView').removeClass('d-none').attr('href', @json(route('fnf.index')) + readView()); }
    $('#fnfSaveView').on('click', function () {
        const qs = '?' + $('#fnfFilterForm').serialize();
        try { localStorage.setItem(VIEW_KEY, qs); $('#fnfOpenView').removeClass('d-none').attr('href', @json(route('fnf.index')) + qs);
            Swal.fire({icon: 'success', title: 'Filter view saved', text: 'Open it any time with "My saved view" (in this browser).', timer: 1800, showConfirmButton: false});
        } catch (e) { Swal.fire('Not saved', 'This browser does not allow saving the view.', 'warning'); }
    });
    // check dropdowns: label shows how many are chosen
    $('.fnf-check-dd').each(function () {
        const $dd = $(this), all = $dd.data('all');
        const upd = () => { const n = $dd.find('input:checked').length; $dd.find('.dd-label').text(n ? n + ' selected' : all); };
        $dd.on('change', 'input', upd); upd();
    });
    $('.fnf-check-dd .dropdown-menu').on('click', e => e.stopPropagation());

    let cur = null;
    function prePanel(j) {
        if (!j.pre_ready) return '';
        const s = j.s || {}, done = j.stage === 'cleared', ck = j.check || {};
        const opts = Object.entries(STATUSES).filter(([k]) => k !== 'cleared').map(([k, l]) => `<option value="${k}" ${(s.pre_status || 'not_started') === k ? 'selected' : ''}>${esc(l)}</option>`).join('');
        const execs = Object.assign({}, EXECS);
        if (s.assigned_to && !execs[s.assigned_to]) execs[s.assigned_to] = j.exec_name || ('User #' + s.assigned_to);   // assigned earlier, no longer in the Finance list
        const ex = '<option value="">Not assigned</option>' + Object.entries(execs).map(([k, l]) => `<option value="${k}" ${String(s.assigned_to || '') === String(k) ? 'selected' : ''}>${esc(l)}</option>`).join('');
        const checks = Object.entries(CHECKLIST).map(([k, l]) => { const v = ck[k]; const by = v ? String(v).split('|') : null;
            return `<div class="form-check"><input class="form-check-input fnf-ck" type="checkbox" id="ck_${k}" value="${k}" ${v ? 'checked' : ''} ${done ? 'disabled' : ''}><label class="form-check-label" for="ck_${k}">${esc(l)}${by ? ` <span class="text-muted small">(${esc(by[1] || '')}, ${d(by[0])})</span>` : ''}</label></div>`; }).join('');
        const fus = (j.followups || []).map(f => `<div><div class="small text-muted">${d(f.created_at)} · ${esc(f.created_by_name || '')}${f.next_date ? ' · next ' + d(f.next_date) : ''}</div>${esc(f.note)}</div>`).join('');
        const title = j.stage === 'pre' ? 'Pre-Finance working (LWD crossed, HR clearance pending)' : 'Finance working (carried over from Pre-Finance)';
        return `<div class="fnf-pre-panel mb-3"><div class="row g-3">
            <div class="col-lg-5"><p class="fw-semibold small mb-2">${title}</p>
                <div class="row g-2 mb-2"><div class="col-sm-6"><label class="small text-muted" for="fnfPreStatus">Working status</label><select id="fnfPreStatus" class="form-select form-select-sm" ${done ? 'disabled' : ''}>${opts}</select></div>
                <div class="col-sm-6"><label class="small text-muted" for="fnfExec">Assigned executive</label><select id="fnfExec" class="form-select form-select-sm" ${done ? 'disabled' : ''}>${ex}</select></div></div>
                <p class="small text-muted mb-1">Checklist</p>${checks}
                ${done ? '' : '<button class="btn btn-sm btn-outline-primary mt-2" data-act="pre">Save working</button>'}</div>
            <div class="col-lg-7"><p class="fw-semibold small mb-2">Follow-ups <span class="text-muted fw-normal">(${Number(s.followup_count || 0)}${s.next_followup_date ? ', next ' + d(s.next_followup_date) : ''})</span></p>
                ${done ? '' : `<div class="row g-2 mb-2"><div class="col-md-8"><label class="small text-muted" for="fnfFuNote">Follow-up remark</label><textarea id="fnfFuNote" rows="2" maxlength="1000" class="form-control form-control-sm" placeholder="Whom you followed up and what was agreed"></textarea></div>
                <div class="col-md-4"><label class="small text-muted" for="fnfFuNext">Next follow-up date</label><input type="date" id="fnfFuNext" class="form-control form-control-sm"><button class="btn btn-sm btn-primary mt-2 w-100" data-act="followup">Add follow-up</button></div></div>`}
                <div class="fnf-fu-list">${fus || '<div class="text-muted border-0">No follow-up recorded yet.</div>'}</div></div>
        </div></div>`;
    }
    function render(j) {
        const w = j.w, s = j.s || {}, done = j.stage === 'cleared', pre = j.stage === 'pre';
        const fin = (h) => Number(w.expense_total) - Number(w.ledger_balance) + Number(h || 0);
        const line = (n, t, a, src) => `<tr><td>${n}</td><td>${t}</td><td class="fnf-num">${a}</td><td class="small text-muted">${src}</td></tr>`;
        // FNF-LIVE-01 (21 Nov 2026, testing point 4): View = the employee's summary sheet of that month; "Now" = claims' status today
        const live = j.live || {};
        // FNF-SUM-01 (28 Nov 2026, testing point 45): the full summary sheet of E-Home (every day and line, all claims but deactivated)
        const sumUrl = (m) => `${j.summary_url}?e=${encodeURIComponent(j.e.EmployeeID)}&m=${m.month}&y=${m.year}&nn=1&c=${j.company || ''}`;
        const nowCell = (m) => { const l = live[m.year + '-' + m.month]; if (!l) return '<span class="text-muted">-</span>';
            return `<div class="fw-semibold">${esc(l.month)}</div>` + (l.claims || []).map(c => `<div>${esc(c.status)}: ${c.n} (₹${fmt(c.amount)})</div>`).join('') + (l.hard_copy ? `<div class="text-muted">Hard copy ${d(l.hard_copy)}</div>` : ''); };
        const months = (w.months || []).map(m => `<tr><td class="text-nowrap">${esc(m.label)}<div><a class="small" target="_blank" rel="noopener" href="${sumUrl(m)}"><i class="ri-eye-line"></i> View</a></div></td><td>${esc(m.status)}</td><td class="fnf-num">${m.claims}</td><td class="fnf-num">${m.odo_days || '-'}</td><td class="fnf-num">${fmt(m.eligible)}</td><td class="fnf-num">${m.waiting ? fmt(m.waiting) : '-'}</td><td class="fnf-num">${m.excluded ? fmt(m.excluded) : '-'}</td><td class="small">${(m.notes || []).map(esc).join('<br>')}</td><td class="small fnf-now">${nowCell(m)}</td></tr>`).join('');
        const holds = (w.hold || []).map(h => `<tr><td>${esc(h.label)}<div><a class="small" target="_blank" rel="noopener" href="${sumUrl(h)}"><i class="ri-eye-line"></i> View</a></div></td><td class="fnf-num">${fmt(h.amount)}<div class="small text-muted">${h.verified ? 'verified amount' : 'approved amount'}</div></td><td class="small text-muted">${esc(h.remark)}</td></tr>`).join('');
        // FNF-PEND-01 (28 Nov 2026, testing point 47): open months after the last verified one - stage and who has it
        const pend = (j.pending || []).map(p => `<tr><td class="text-nowrap">${esc(p.label)}</td><td class="fnf-num">${fmt(p.claim)}</td><td class="fnf-num">${p.verified === null ? '<span class="text-muted">-</span>' : fmt(p.verified)}</td>
            <td><span class="badge ${p.payment === 'Paid' ? 'bg-success' : (p.payment === 'Pending' ? 'bg-warning text-dark' : 'bg-info text-dark')}">${esc(p.payment)}</span></td><td class="fw-semibold">${esc(p.stage)}</td><td>${esc(p.with)}</td>
            <td><a class="small" target="_blank" rel="noopener" href="${sumUrl(p)}"><i class="ri-eye-line"></i> View</a></td></tr>`).join('');
        const lwd = j.e.lwd || j.e.DateOfSepration;
        const clearBtns = done ? '<button class="btn btn-sm btn-outline-secondary" data-act="reopen">Reopen</button>'
            : (pre ? '<button class="btn btn-sm btn-outline-primary" data-act="save">Save</button><span class="small text-muted align-self-center">Final Finance clearance opens after HR clearance in ESS.</span>'
                   : '<button class="btn btn-sm btn-outline-primary" data-act="save">Save</button><button class="btn btn-sm btn-success" data-act="clear">Finance clearance done</button>');
        $('#fnfTitle').text(`FNF working - ${j.e.EmpCode} ${j.e.name}`);
        $('#fnfBody').html(prePanel(j) + `
            <div class="row g-3">
              <div class="col-lg-5">
                <div class="small text-muted mb-1">Last working day ${d(lwd)} · resigned ${d(j.e.resigned || j.e.DateOfResignation)}${pre ? ' · <span class="text-warning-emphasis">HR clearance pending</span>' : ''}${done ? ' · <span class="text-success">Finance clearance done ' + d(s.cleared_at) + '</span>' : ''}</div>
                <table class="table table-sm fnf-work mb-2"><tr class="table-light"><th>#</th><th>Particulars</th><th class="fnf-num">Amount (₹)</th><th></th></tr>
                  ${line(1, 'Ledger balance (advance / imprest held)', '- ' + fmt(w.ledger_balance), 'System')}
                  ${line(2, 'Payment hold amount (after resignation)', fmt(w.hold_amount), 'System')}
                  ${line(3, 'Current month eligible expense', fmt(w.expense_current), 'Expense rules')}
                  ${line(4, 'Previous month pending eligible expense', fmt(w.expense_previous), 'Expense rules')}
                  ${line(5, 'Other eligible pending expenses', fmt(w.expense_other), 'Expense rules')}
                  <tr class="tot"><td>6</td><td>Total expense / payment adjustment (2 to 5)</td><td class="fnf-num">${fmt(w.expense_total)}</td><td></td></tr>
                  <tr><td>7</td><td>HR recovery (-) / payment (+)</td><td class="fnf-num"><input type="number" step="0.01" id="fnfHr" class="form-control form-control-sm text-end" value="${Number(j.hr || 0)}" ${done ? 'disabled' : ''} aria-label="HR recovery or payment"></td><td class="small text-muted">HR</td></tr>
                  <tr class="tot"><td>8</td><td>${pre ? 'Preliminary settlement' : 'Final FNF balance'}</td><td class="fnf-num" id="fnfFinal"></td><td></td></tr>
                </table>
                <label class="small text-muted" for="fnfHrRemark">HR remark</label><input id="fnfHrRemark" class="form-control form-control-sm mb-2" maxlength="500" value="${esc(s.hr_remark || '')}" ${done ? 'disabled' : ''}>
                <label class="small text-muted" for="fnfRemark">Finance remark</label><input id="fnfRemark" class="form-control form-control-sm mb-2" maxlength="500" value="${esc(done ? (s.clear_remark || '') : '')}">
                <div class="d-flex flex-wrap gap-2">${clearBtns}</div>
                ${w.waiting > 0 ? `<div class="small text-warning mt-2">₹${fmt(w.waiting)} of claims wait for hard copies until ${d(w.hard_copy_until)}; clearance is possible after that date.</div>` : ''}
                ${w.excluded > 0 ? `<div class="small text-muted mt-1">₹${fmt(w.excluded)} left out by the expense rules (see the months).</div>` : ''}
                ${w.rules ? `<div class="small text-muted mt-1">Rules used (F&amp;F Rules, as on the last working day): odometer free days ${w.rules.odo_free_days}, approval above that ${w.rules.odo_needs_approval ? 'needed' : 'not needed'}, hard-copy wait ${w.rules.hard_copy_wait_days} days, hold months ${w.rules.include_hold_months ? 'counted' : 'not counted'}.</div>` : ''}
              </div>
              <div class="col-lg-7">
                <p class="fw-semibold small mb-1">Pending status - every month after the last verified one</p>
                <table class="table table-sm table-bordered fnf-work mb-3"><tr class="table-light"><th>Claim month</th><th class="fnf-num">Claim amount</th><th class="fnf-num">Verified amount</th><th>Payment</th><th>Workflow stage</th><th>Pending with</th><th>Summary sheet</th></tr>${pend || '<tr><td colspan="7" class="text-muted">All months up to now are verified.</td></tr>'}</table>
                <p class="fw-semibold small mb-1">Payment hold - payable with F&amp;F (rule 1)</p>
                <table class="table table-sm fnf-work mb-3"><tr class="table-light"><th>Month</th><th class="fnf-num">Amount</th><th>Hold remark</th></tr>${holds || '<tr><td colspan="3" class="text-muted">No month on hold.</td></tr>'}</table>
                <p class="fw-semibold small mb-1">Months not yet approved for payment (rule 2)</p>
                <table class="table table-sm fnf-work"><tr class="table-light"><th>Month</th><th>Status</th><th class="fnf-num">Claims</th><th class="fnf-num">Odo days</th><th class="fnf-num">Eligible</th><th class="fnf-num">Waiting</th><th class="fnf-num">Left out</th><th>Rule (as on the last working day)</th><th>Now (real-time claim status)</th></tr>${months || '<tr><td colspan="9" class="text-muted">None.</td></tr>'}</table>
              </div>
            </div>`);
        const upd = () => { const f = fin($('#fnfHr').val()); $('#fnfFinal').html(`<span class="${f >= 0 ? 'fnf-pay' : 'fnf-rec'}">${f >= 0 ? 'Pay' : 'Recover'} ${fmt(Math.abs(f))}</span>`); };
        $('#fnfHr').on('input', upd); upd();
    }
    function load() {
        $.getJSON(@json(url('fnf')) + '/' + cur).done(render).fail(x => $('#fnfBody').html('<div class="text-danger">' + esc((x.responseJSON && x.responseJSON.message) || 'Could not load.') + '</div>'));
    }
    let changed = false;
    $(document).on('click', '[data-fnf]', function () {
        cur = $(this).data('fnf');
        $('#fnfBody').html('<div class="text-muted">Working it out…</div>');
        bootstrap.Modal.getOrCreateInstance($('#fnfModal')[0]).show();
        load();
    });
    $('#fnfModal').on('hidden.bs.modal', () => { if (changed) location.reload(); });
    $(document).on('click', '#fnfBody [data-act]', function () {
        const act = $(this).data('act');
        if (act === 'clear' && !confirm('Mark the Finance clearance done? The working is kept as it is now.')) return;
        if (act === 'followup' && !$('#fnfFuNote').val().trim()) { Swal.fire('Follow-up remark', 'Write what was followed up.', 'warning'); return; }
        const data = {action: act, hr_amount: $('#fnfHr').val(), hr_remark: $('#fnfHrRemark').val(), remark: $('#fnfRemark').val()};
        if (act === 'pre') { Object.assign(data, {pre_status: $('#fnfPreStatus').val(), assigned_to: $('#fnfExec').val() || '', checklist: $('.fnf-ck:checked').map((i, el) => el.value).get()}); }
        if (act === 'followup') { Object.assign(data, {note: $('#fnfFuNote').val(), next_date: $('#fnfFuNext').val() || ''}); }
        $(this).prop('disabled', true);
        $.ajax({url: @json(url('fnf')) + '/' + cur, method: 'POST', headers: {'X-CSRF-TOKEN': CSRF}, data})
            .done(r => {
                if (act === 'pre' || act === 'followup') { changed = true; Swal.fire({icon: 'success', title: r.message, timer: 1200, showConfirmButton: false}); load(); return; }
                Swal.fire('Done', r.message, 'success').then(() => location.reload());
            })
            .fail(x => { Swal.fire('Not saved', (x.responseJSON && (x.responseJSON.message || Object.values(x.responseJSON.errors || {}).flat().join(' '))) || 'Not saved.', 'warning'); $(this).prop('disabled', false); });
    });
});
</script>
@endpush
