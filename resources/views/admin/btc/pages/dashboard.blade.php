{{-- BTC-REQ-03 page 1: BTC Dashboard.
     BTC-DASH-58 (1 Dec 2026, testing point 58): financial and operational overview - filters, KPI cards with drill-down,
     stage-wise pendency, my work queue, ageing, exceptions and analyses. Figures: App\Services\Btc\BtcDashboard. --}}
@extends('layouts.app')
@section('content')
@php
    $inr = fn ($n) => '₹'.\App\Support\IndianNumber::format((float) $n);
    $sel = fn ($k) => array_map('strval', (array) request($k, []));
    $q = request()->except(['export', 'queue']);
    $drill = fn (array $p) => $links ? route('btc.register', array_merge(request()->only(['fy', 'basis', 'from', 'to', 'dept', 'vendor', 'cat', 'stage', 'loc', 'emp', 'rtype', 'source', 'with', 'pay', 'adv', 'age']), ['dash' => 1], $p)) : null;
    $moreKeys = ['vendor', 'cat', 'loc', 'emp', 'source', 'stage', 'with', 'pay', 'adv', 'age'];
    $moreUsed = collect($moreKeys)->contains(fn ($k) => filled(request($k)));
    $anyFilter = $moreUsed || collect(['fy', 'from', 'to', 'dept', 'rtype'])->contains(fn ($k) => filled(request($k)));
    $basis = array_key_exists((string) request('basis'), \App\Services\Btc\BtcDashboard::BASES) ? request('basis') : 'raised';
    $sevTone = ['high' => 'btd-sev-h', 'medium' => 'btd-sev-m', 'low' => 'btd-sev-l'];
@endphp
<style>
    .btd-head { display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; font-size: .78rem; color: #64748b; margin: -4px 0 10px; }
    .btd-head b { color: #1e293b; font-weight: 600; }
    .btd-head .btd-act { margin-left: auto; display: flex; gap: 6px; }
    .btd-filters { border: 1px solid #e3e9f0; border-radius: 12px; background: #fbfcfe; margin-bottom: 12px; }
    .btd-filters > summary { list-style: none; cursor: pointer; display: flex; align-items: center; gap: 8px; padding: 8px 14px; font-weight: 600; font-size: .84rem; color: #1e293b; }
    .btd-filters > summary::-webkit-details-marker { display: none; }
    .btd-filters .btd-fb { padding: 4px 14px 12px; border-top: 1px solid #eef2f7; }
    .btd-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 8px 12px; margin-top: 8px; }
    .btd-grid label { display: block; font-size: .7rem; color: #64748b; margin-bottom: 2px; }
    .btd-range { display: flex; gap: 4px; } .btd-range input { min-width: 0; }
    .btd-dd .dropdown-toggle { width: 100%; text-align: left; display: flex; justify-content: space-between; align-items: center; background: #fff; border: 1px solid #ced4da; color: #334155; }
    .btd-dd .dropdown-menu { max-height: 280px; overflow: auto; min-width: 230px; padding: 6px 10px; }
    .btd-dd .btd-ddq { margin-bottom: 6px; }
    .btd-kpis { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 10px; margin-bottom: 8px; }
    .btd-kpi { display: block; background: #fff; border: 1px solid #e3e9f0; border-radius: 12px; padding: 10px 12px; color: #334155; text-decoration: none; position: relative; }
    a.btd-kpi:hover { border-color: #93c5fd; }
    .btd-kpi .l { font-size: .72rem; color: #64748b; display: flex; gap: 4px; align-items: center; }
    .btd-kpi .v { font-size: 1.2rem; font-weight: 700; color: #0f172a; font-variant-numeric: tabular-nums; margin-top: 2px; }
    .btd-kpi .s { font-size: .7rem; color: #94a3b8; }
    .btd-kpi.warn .v { color: #b91c1c; } .btd-kpi.good .v { color: #047857; }
    .btd-kpi2 { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
    .btd-kpi2 .btd-kpi { padding: 7px 12px; background: #fbfcfe; } .btd-kpi2 .btd-kpi .v { font-size: 1rem; }
    .btd-t { width: 100%; font-size: .8rem; }
    .btd-t th { font-size: .72rem; color: #475569; font-weight: 600; background: #f8fafc; padding: 6px 8px; border-bottom: 1px solid #e8edf3; white-space: nowrap; }
    .btd-t td { padding: 6px 8px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
    .btd-t .n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .btd-t tr.zero td { color: #94a3b8; }
    .btd-bar { display: inline-block; height: 6px; border-radius: 3px; background: #93c5fd; vertical-align: middle; min-width: 2px; }
    .btd-sev { display: inline-block; border-radius: 999px; padding: 1px 8px; font-size: .68rem; font-weight: 600; }
    .btd-sev-h { background: #fee2e2; color: #991b1b; } .btd-sev-m { background: #fef3c7; color: #92400e; } .btd-sev-l { background: #e0f2fe; color: #075985; }
    .btd-od { color: #b91c1c; font-weight: 600; }
    .btd-prio-High { color: #b91c1c; font-weight: 600; } .btd-prio-Medium { color: #b45309; font-weight: 600; } .btd-prio-Normal { color: #475569; }
    .btd-tabs { display: inline-flex; gap: 2px; background: #f1f5f9; padding: 3px; border-radius: 9px; }
    .btd-tabs a, .btd-tabs button { border: 0; background: none; font-size: .74rem; padding: 4px 10px; border-radius: 7px; color: #475569; text-decoration: none; }
    .btd-tabs .active { background: #fff; color: #1e3a8a; box-shadow: 0 1px 3px rgba(15, 23, 42, .12); }
    .btd-more-rows tr.btd-x { display: none; } .btd-more-rows.all tr.btd-x { display: table-row; }
    .btd-zero-ex { display: none; } .btd-ex-all .btd-zero-ex { display: table-row; }
    @media (max-width: 1199px) { .btd-kpis, .btd-kpi2 { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 575px) { .btd-kpis, .btd-kpi2 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>
<div class="page-content"><div class="container-fluid xe-screen btc-ui">
    @include('admin.btc.pages._nav', ['title' => 'BTC Dashboard', 'icon' => 'ri-dashboard-3-line', 'sub' => 'Financial & operational overview'])
    <div class="btd-head">
        <span>Company <b>{{ session('company_name', session('company_id', 1) == 11 ? 'VNR Vegetable Nursery' : 'VNR Seeds') }}</b></span>
        <span>Data access <b>{{ $scope['label'] }}</b></span>
        <span>Date basis <b>{{ \App\Services\Btc\BtcDashboard::BASES[$basis] }}</b></span>
        <span>Refreshed <b>{{ now()->format('d-m-Y H:i') }}</b></span>
        <span class="btd-act">
            <a href="{{ request()->fullUrl() }}" class="xe-btn xe-btn-plain"><i class="ri-refresh-line"></i>Refresh</a>
            @if ($canExport)<a href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}" class="xe-btn xe-btn-green"><i class="ri-file-excel-2-line"></i>Export Excel</a>@endif
        </span>
    </div>

    {{-- filters --}}
    <details class="btd-filters" {{ $anyFilter ? 'open' : '' }}>
        <summary><i class="ri-filter-3-line"></i>Filters @if ($anyFilter)<span class="badge bg-primary-subtle text-primary">{{ $shown }} of {{ $total }} requests</span>@endif<i class="ri-arrow-down-s-line ms-auto"></i></summary>
        <form method="get" class="btd-fb" id="btdForm">
            <input type="hidden" name="queue" value="{{ $queue }}">
            <div class="btd-grid">
                <div><label for="btdFy">Financial year</label><select id="btdFy" name="fy" class="form-select form-select-sm"><option value="">All years</option>@foreach ($opts['years'] as $y => $l)<option value="{{ $y }}" @selected((string) request('fy') === (string) $y)>{{ $l }}</option>@endforeach</select></div>
                <div><label for="btdBasis">Date basis</label><select id="btdBasis" name="basis" class="form-select form-select-sm">@foreach (\App\Services\Btc\BtcDashboard::BASES as $k => $l)<option value="{{ $k }}" @selected($basis === $k)>{{ $l }}</option>@endforeach</select></div>
                <div><label>From - to</label><div class="btd-range"><input type="date" name="from" value="{{ request('from') }}" class="form-control form-control-sm" aria-label="From date"><input type="date" name="to" value="{{ request('to') }}" class="form-control form-control-sm" aria-label="To date"></div></div>
                <div><label>Department</label>@include('admin.btc.pages._dd', ['name' => 'dept', 'items' => array_combine($opts['dept'], $opts['dept']), 'all' => 'All departments'])</div>
                <div><label for="btdRt">Request type</label><select id="btdRt" name="rtype" class="form-select form-select-sm"><option value="">All request types</option>@foreach ((array) config('btc.route_choices') as $k => $v)<option value="{{ $k }}" @selected(request('rtype') === $k)>{{ $v[0] }}</option>@endforeach<option value="direct_bill" @selected(request('rtype') === 'direct_bill')>Finance bill upload (not a request type)</option></select></div>
            </div>
            <div id="btdMore" class="{{ $moreUsed ? '' : 'd-none' }}"><div class="btd-grid">
                <div><label>Company</label><input class="form-control form-control-sm" value="{{ session('company_name', 'Current company') }}" disabled aria-label="Company (switch it from the top bar)"></div>
                <div><label>Branch / location</label>@include('admin.btc.pages._dd', ['name' => 'loc', 'items' => array_combine($opts['loc'], $opts['loc']), 'all' => 'All locations'])</div>
                <div><label for="btdEmp">Employee</label><input id="btdEmp" name="emp" value="{{ request('emp') }}" class="form-control form-control-sm" placeholder="Code or name"></div>
                <div><label>Vendor</label>@include('admin.btc.pages._dd', ['name' => 'vendor', 'items' => array_combine($opts['vendor'], $opts['vendor']), 'all' => 'All vendors'])</div>
                <div><label>Expense category</label>@include('admin.btc.pages._dd', ['name' => 'cat', 'items' => collect(config('btc.categories'))->map(fn ($v, $k) => $v['label'] ?? $k)->all(), 'all' => 'All categories'])</div>
                <div><label for="btdSrc">Bill source</label><select id="btdSrc" name="source" class="form-select form-select-sm"><option value="">All</option>@foreach ((array) config('btc.bill_sources') as $k => $l)<option value="{{ $k }}" @selected(request('source') === $k)>{{ $l }}</option>@endforeach</select></div>
                <div><label>Current process stage</label>@include('admin.btc.pages._dd', ['name' => 'stage', 'items' => collect(config('btc.statuses'))->except(['draft', 'dms_processed', 'checked', 'with_treasury', 'dept_approved'])->all(), 'all' => 'All stages'])</div>
                <div><label for="btdWith">Pending with</label><select id="btdWith" name="with" class="form-select form-select-sm"><option value="">All</option>@foreach ($opts['with'] as $w)<option @selected(request('with') === $w)>{{ $w }}</option>@endforeach</select></div>
                <div><label for="btdPay">Payment status</label><select id="btdPay" name="pay" class="form-select form-select-sm"><option value="">All</option>@foreach (['Not Initiated', 'Processing', 'Paid', 'Failed'] as $p)<option @selected(request('pay') === $p)>{{ $p }}</option>@endforeach</select></div>
                <div><label for="btdAdv">Advance status</label><select id="btdAdv" name="adv" class="form-select form-select-sm"><option value="">All</option>@foreach (['none' => 'No advance', 'requested' => 'Requested, not paid', 'outstanding' => 'Paid, outstanding', 'settled' => 'Settled'] as $k => $l)<option value="{{ $k }}" @selected(request('adv') === $k)>{{ $l }}</option>@endforeach</select></div>
                <div><label for="btdAge">Ageing (at present stage)</label><select id="btdAge" name="age" class="form-select form-select-sm"><option value="">All</option>@foreach (array_keys(\App\Services\Btc\BtcDashboard::BUCKETS) as $b)<option @selected(request('age') === $b)>{{ $b }}</option>@endforeach</select></div>
            </div></div>
            <div class="d-flex flex-wrap gap-2 mt-2">
                <button class="xe-btn xe-btn-main"><i class="ri-check-line"></i>Apply filters</button>
                <a class="xe-btn xe-btn-plain" href="{{ route('btc.dashboard') }}"><i class="ri-refresh-line"></i>Reset filters</a>
                <button type="button" class="xe-btn xe-btn-plain" id="btdMoreBtn" aria-controls="btdMore" aria-expanded="{{ $moreUsed ? 'true' : 'false' }}"><i class="ri-equalizer-line"></i><span>{{ $moreUsed ? 'Fewer filters' : 'More filters' }}</span></button>
                <button type="button" class="xe-btn xe-btn-plain" id="btdSave"><i class="ri-bookmark-line"></i>Save filter view</button>
                <a class="xe-btn xe-btn-plain d-none" id="btdOpen" href="#"><i class="ri-bookmark-fill"></i>My saved view</a>
            </div>
        </form>
    </details>
    @foreach ($notes as $n)<div class="alert alert-light border py-1 px-2 small mb-2"><i class="ri-information-line"></i> {{ $n }}</div>@endforeach

    {{-- KPI cards --}}
    @php
        $card = function ($label, $value, $sub, $tip, $set, $tone = '') use ($drill) {
            $u = $drill(['set' => $set]);
            $tag = $u ? 'a href="'.e($u).'"' : 'div';
            $end = $u ? 'a' : 'div';
            return '<'.$tag.' class="btd-kpi '.$tone.'" title="'.e($tip).'"><span class="l">'.e($label).' <i class="ri-information-line" aria-hidden="true"></i></span><div class="v">'.e($value).'</div><div class="s">'.e($sub).'</div></'.$end.'>';
        };
    @endphp
    <div class="btd-kpis">
        {!! $card('Total BTC value', $inr($kpi['value']), $kpi['requests'].' requests', 'One value per live request: the invoice amount, else the booking amount, else the quotation, else the estimate. Cancelled and rejected requests are left out.', 'live') !!}
        {!! $card('Total invoice value', $inr($kpi['invoice']), $kpi['invoices'].' invoices', 'Actual invoice amounts of live requests that have a bill.', 'invoices') !!}
        {!! $card('Pending bill amount', $inr($kpi['unpaid']), $kpi['unpaid_n'].' bills unpaid', 'Gross invoice amount not yet paid (invoice minus paid), bills not paid / closed.', 'unpaid', $kpi['unpaid'] > 0 ? 'warn' : '') !!}
        {!! $card('Total paid', $inr($kpi['paid']), 'to vendors', 'Payments recorded by Treasury on live requests.', 'paid', 'good') !!}
        {!! $card('Outstanding advances', $inr($kpi['adv_out']), $kpi['adv_out_n'].' requests', 'Advance paid (with TDS) minus adjusted against invoices and refunds received.', 'adv_out', $kpi['adv_out'] > 0 ? 'warn' : '') !!}
        {!! $card('Overdue cases', number_format($kpi['overdue']), 'past the stage time', 'Open requests that have been at their present stage longer than its time limit (BTC Settings / escalation days).', 'overdue', $kpi['overdue'] ? 'warn' : '') !!}
    </div>
    <div class="btd-kpi2">
        {!! $card('Total BTC requests', number_format($kpi['requests']), $kpi['dead'] ? $kpi['dead'].' cancelled / rejected not counted' : 'live', 'Requests not cancelled or rejected.', 'live') !!}
        {!! $card('Net payable outstanding', $inr($kpi['net_out']), 'after TDS, not yet paid', 'Net payable (after TDS and advance adjustment) of bills not yet paid, minus what is already paid.', 'net_out') !!}
        {!! $card('Advance paid', $inr($kpi['adv_paid']), 'to vendors', 'Advances paid on live requests.', 'adv_paid') !!}
        {!! $card('Bills awaited', number_format($kpi['awaited']), 'booked / advance paid, no bill', 'Requests booked or with the advance paid and no invoice yet.', 'awaited') !!}
        {!! $card('Open cases', number_format($kpi['open']), 'not paid / closed', 'Live requests not yet paid or closed.', 'open') !!}
        {!! $card('Closed cases', number_format($kpi['closed']), 'paid or closed', 'Live requests paid or closed.', 'closed', 'good') !!}
    </div>

    <div class="row g-3">
        {{-- stage-wise pendency --}}
        <div class="col-xl-7">
            <section class="xe-section">
                <div class="xe-section-hdr"><span class="xe-section-title"><i class="ri-flow-chart"></i>Stage-wise pending work</span><span class="small text-muted ms-auto">Unit per stage: requests, advance requests, bills or payments</span></div>
                <div class="table-responsive"><table class="btd-t">
                    <thead><tr><th>Process stage</th><th>Counts</th><th class="n">Pending</th><th class="n">Value</th><th class="n">Overdue</th><th>Pending with</th><th>Oldest pending</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($stages as $s)
                        <tr class="{{ $s['count'] ? '' : 'zero' }}">
                            <td>{{ $s['label'] }}</td><td class="small text-muted">{{ $s['unit'] }}</td>
                            <td class="n fw-semibold">{{ $s['count'] }}</td><td class="n">{{ $s['count'] ? $inr($s['value']) : '-' }}</td>
                            <td class="n {{ $s['overdue'] ? 'btd-od' : '' }}" title="Time limit {{ $s['sla'] }} day(s)">{{ $s['overdue'] ?: '-' }}</td>
                            <td class="small">{{ $s['with'] }}</td>
                            <td class="small text-nowrap">@if ($s['oldest'])<a href="{{ route('btc.index', ['case' => $s['oldest']['id']]) }}">{{ $s['oldest']['case'] }}</a> · {{ $s['oldest']['days'] }}d@else - @endif</td>
                            <td>@if ($s['count'] && $links)<a class="xe-btn xe-btn-plain py-0 px-2" href="{{ $s['url'] }}">View</a>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </section>
        </div>
        {{-- exceptions --}}
        <div class="col-xl-5">
            <section class="xe-section" id="btdEx">
                <div class="xe-section-hdr"><span class="xe-section-title"><i class="ri-error-warning-line"></i>Exceptions</span>
                    <button type="button" class="btn btn-link btn-sm ms-auto p-0" id="btdExAll">Show all rules</button></div>
                <div class="table-responsive"><table class="btd-t">
                    <thead><tr><th>Exception</th><th class="n">Count</th><th class="n">Oldest</th><th>Responsible</th><th>Severity</th></tr></thead>
                    <tbody>
                    @php $active = collect($exceptions)->where('count', '>', 0)->count(); @endphp
                    @foreach ($exceptions as $e)
                        <tr class="{{ $e['count'] ? '' : 'zero btd-zero-ex' }}">
                            <td>@if ($e['count'] && $links)<a href="{{ $e['url'] }}">{{ $e['label'] }}</a>@else{{ $e['label'] }}@endif</td>
                            <td class="n fw-semibold">{{ $e['count'] }}</td><td class="n">{{ $e['oldest'] !== null ? $e['oldest'].'d' : '-' }}</td>
                            <td class="small">{{ $e['role'] }}</td><td><span class="btd-sev {{ $sevTone[$e['sev']] }}">{{ ucfirst($e['sev']) }}</span></td>
                        </tr>
                    @endforeach
                    @unless ($active)<tr><td colspan="5" class="text-center text-success small py-3">No active exceptions.</td></tr>@endunless
                    </tbody>
                </table></div>
            </section>
        </div>

        {{-- my work queue --}}
        <div class="col-12">
            <section class="xe-section">
                <div class="xe-section-hdr"><span class="xe-section-title"><i class="ri-task-line"></i>{{ ['me' => 'My work queue', 'team' => 'My team\'s open requests', 'all' => 'All open requests'][$queue] }} <span class="text-muted fw-normal">({{ count($work) }})</span></span>
                    <span class="btd-tabs ms-auto">
                        <a href="{{ request()->fullUrlWithQuery(['queue' => 'me']) }}" class="{{ $queue === 'me' ? 'active' : '' }}">Mine</a>
                        @if (in_array($scope['level'], ['team', 'department'], true) && ! empty($scope['employees']))<a href="{{ request()->fullUrlWithQuery(['queue' => 'team']) }}" class="{{ $queue === 'team' ? 'active' : '' }}">Team</a>@endif
                        @if ($links)<a href="{{ request()->fullUrlWithQuery(['queue' => 'all']) }}" class="{{ $queue === 'all' ? 'active' : '' }}">{{ $scope['level'] === 'company' ? 'Company' : 'My scope' }}</a>@endif
                    </span></div>
                <div class="table-responsive btd-more-rows" id="btdWork"><table class="btd-t">
                    <thead><tr><th>BTC case ID</th><th>Employee</th><th>Vendor</th><th>Category</th><th>Current stage</th><th class="n">Amount</th><th>Pending since</th><th class="n">Days</th><th>{{ $queue === 'me' ? 'Next action' : 'Pending with' }}</th><th>Priority</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($work as $i => $w)
                        <tr class="{{ $i >= 15 ? 'btd-x' : '' }}">
                            <td class="fw-semibold text-nowrap">{{ $w['case'] }}</td><td>{{ $w['employee'] }}</td><td>{{ $w['vendor'] }}</td><td>{{ $w['category'] }}</td>
                            <td class="small">{{ $w['stage'] }}</td><td class="n">{{ $inr($w['amount']) }}</td><td class="text-nowrap">{{ $w['since'] }}</td>
                            <td class="n {{ $w['over'] ? 'btd-od' : '' }}">{{ $w['days'] }}</td><td class="small">{{ $w['next'] }}</td>
                            <td class="btd-prio-{{ $w['priority'] }}">{{ $w['priority'] }}</td>
                            <td><a class="xe-btn xe-btn-blue py-0 px-2" href="{{ route('btc.index', ['case' => $w['id']]) }}">{{ $queue === 'me' ? 'Process' : 'View' }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="11" class="text-center text-muted small py-3">{{ $queue === 'me' ? 'Nothing is waiting for you.' : 'No open requests.' }}</td></tr>
                    @endforelse
                    </tbody>
                </table>@if (count($work) > 15)<div class="text-center py-1"><button type="button" class="btn btn-link btn-sm btd-viewall">View all {{ count($work) }}</button></div>@endif</div>
            </section>
        </div>

        {{-- ageing --}}
        <div class="col-12">
            <section class="xe-section">
                <div class="xe-section-hdr"><span class="xe-section-title"><i class="ri-time-line"></i>Ageing</span></div>
                <div class="row g-0">
                    @foreach (['overall' => ['Overall case ageing', 'since the request was raised (open requests)'], 'stage' => ['Current-stage ageing', 'since the request reached its present stage'], 'bill' => ['Bill submission ageing', 'booked / advance paid, no bill yet'], 'advance' => ['Outstanding advance ageing', 'since the advance was paid; value = balance']] as $k => [$title, $what])
                        @php $mx = max(1, collect($ageing[$k])->max('count')); @endphp
                        <div class="col-md-6 col-xl-3 p-2"><div class="small fw-semibold">{{ $title }}</div><div class="small text-muted mb-1">{{ $what }}</div>
                            <table class="btd-t"><tbody>
                            @foreach ($ageing[$k] as $b => $x)
                                <tr class="{{ $x['count'] ? '' : 'zero' }}"><td class="text-nowrap">@if ($x['count'] && $links && $k !== 'advance' && $k !== 'bill')<a href="{{ $drill(['set' => 'age:'.$b]) }}">{{ $b }}</a>@else{{ $b }}@endif</td>
                                    <td style="width:35%"><span class="btd-bar" style="width:{{ round($x['count'] * 100 / $mx) }}%"></span></td>
                                    <td class="n">{{ $x['count'] }}</td><td class="n">{{ $x['count'] ? $inr($x['value']) : '-' }}</td></tr>
                            @endforeach
                            </tbody></table></div>
                    @endforeach
                </div>
            </section>
        </div>

        {{-- analyses --}}
        @php
            $tables = [
                'category' => ['Expense category-wise expenditure', 'Category', ['count' => 'Requests', 'value' => 'Value', 'paid' => 'Paid']],
                'month' => ['Monthly BTC trend (by request month)', 'Month', ['count' => 'Requests', 'value' => 'Value']],
                'rtype' => ['Request type-wise', 'Request type', ['count' => 'Requests', 'value' => 'Value', 'outstanding' => 'Outstanding']],
                'source' => ['Bill source-wise', 'Bill source', ['count' => 'Requests', 'value' => 'Value']],
                'adv' => ['Advance outstanding by department', 'Department', ['count' => 'Requests', 'value' => 'Outstanding']],
            ];
            // BTC-DASH-23 (26 Nov 2026, testing point 23): department-wise and vendor-wise value only for Super Admin
            if ($isSuper) {
                $tables = ['dept' => ['Department-wise BTC value and requests', 'Department', ['count' => 'Requests', 'value' => 'Value', 'paid' => 'Paid', 'outstanding' => 'Outstanding']],
                    'vendor' => ['Vendor-wise value and outstanding payable', 'Vendor', ['count' => 'Requests', 'value' => 'Value', 'outstanding' => 'Outstanding payable']]] + $tables;
            }
        @endphp
        <div class="col-12" id="btdAnalysis"><h6 class="mb-0 mt-1 fw-semibold" style="font-size:.88rem">Reports &amp; analytics</h6></div>
        @foreach ($tables as $key => [$title, $col, $cols])
            @php $list = $analysis[$key]; $mx = max(1, $list->max('value')); @endphp
            <div class="col-lg-6 col-xxl-4">
                <section class="xe-section">
                    <div class="xe-section-hdr"><span class="xe-section-title"><i class="ri-bar-chart-horizontal-line"></i>{{ $title }}</span>@if ($list->count() > 10)<span class="small text-muted ms-auto">Top 10 of {{ $list->count() }}</span>@endif</div>
                    <div class="table-responsive btd-more-rows"><table class="btd-t">
                        <thead><tr><th>{{ $col }}</th><th style="width:22%"></th>@foreach ($cols as $c => $l)<th class="n">{{ $l }}</th>@endforeach</tr></thead>
                        <tbody>
                        @forelse ($list as $i => $r)
                            <tr class="{{ $i >= 10 ? 'btd-x' : '' }}"><td>{{ $r['name'] }}</td><td><span class="btd-bar" style="width:{{ round($r['value'] * 100 / $mx) }}%"></span></td>
                                @foreach ($cols as $c => $l)<td class="n">{{ $c === 'count' ? $r[$c] : $inr($r[$c]) }}</td>@endforeach</tr>
                        @empty
                            <tr><td colspan="{{ count($cols) + 2 }}" class="text-center text-muted small py-3">No BTC requests for these filters.</td></tr>
                        @endforelse
                        </tbody>
                    </table>@if ($list->count() > 10)<div class="text-center py-1"><button type="button" class="btn btn-link btn-sm btd-viewall">View all</button></div>@endif</div>
                </section>
            </div>
        @endforeach

        <div class="col-12">
            <section class="xe-section">
                <div class="xe-section-hdr"><span class="xe-section-title"><i class="ri-list-check-3"></i>Requests by stage (all, including closed)</span></div>
                <div class="xe-section-body btc-stagebar">
                    @forelse ($byStatus as $st => $n)
                        @php $pill = '<span class="btc-pill btc-pill--'.e(config("btc.status_tones.$st", 'stop')).'">'.e(config("btc.statuses.$st", $st)).'</span><span class="btc-stage-n">'.(int) $n.'</span>'; @endphp
                        @if ($links)<a href="{{ $drill(['status' => $st]) }}">{!! $pill !!}</a>@else<span class="btc-stage">{!! $pill !!}</span>@endif
                    @empty
                        <span class="text-muted small">No BTC requests yet.</span>
                    @endforelse
                </div>
            </section>
        </div>
    </div>
    <div class="small text-muted">{{ \App\Support\ReportStamp::text() }}</div>
</div></div>
@endsection
@push('scripts')
<script>
$(function () {
    $('#btdMoreBtn').on('click', function () { const o = $('#btdMore').toggleClass('d-none').is(':visible'); $(this).attr('aria-expanded', o).find('span').text(o ? 'Fewer filters' : 'More filters'); });
    const KEY = 'xeasy.btc.dash.view', base = @json(route('btc.dashboard'));
    const read = () => { try { return localStorage.getItem(KEY); } catch (e) { return null; } };
    if (read()) $('#btdOpen').removeClass('d-none').attr('href', base + read());
    $('#btdSave').on('click', function () { const qs = '?' + $('#btdForm').serialize(); try { localStorage.setItem(KEY, qs); $('#btdOpen').removeClass('d-none').attr('href', base + qs); Swal.fire({icon: 'success', title: 'Filter view saved', text: 'Open it again with "My saved view" (this browser).', timer: 1800, showConfirmButton: false}); } catch (e) { Swal.fire('Not saved', 'This browser does not allow it.', 'warning'); } });
    $('.btd-dd').each(function () { const $d = $(this), all = $d.data('all'); const up = () => { const n = $d.find('input:checked').length; $d.find('.lbl').text(n ? n + ' selected' : all); }; $d.on('change', 'input', up); up(); });
    $('.btd-dd .btd-ddq').on('input', function () { const t = this.value.toLowerCase(); $(this).closest('.dropdown-menu').find('.form-check').each(function () { $(this).toggle($(this).text().toLowerCase().includes(t)); }); });
    $(document).on('click', '.btd-viewall', function () { const $w = $(this).closest('.btd-more-rows').toggleClass('all'); $(this).text($w.hasClass('all') ? 'Show fewer' : 'View all'); });
    $('#btdExAll').on('click', function () { const on = $('#btdEx').toggleClass('btd-ex-all').hasClass('btd-ex-all'); $(this).text(on ? 'Hide zero-count rules' : 'Show all rules'); });
});
</script>
@endpush
