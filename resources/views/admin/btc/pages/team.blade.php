{{-- BTC-TEAM-01 (17 Nov 2026): My Team BTC - a reporting manager's register and summary of the team's BTC requests --}}
@extends('layouts.app')
@section('content')
@php
    $inr = fn ($n) => $n === null || $n === '' ? '' : number_format((float) $n, 0);
    $q = fn (array $extra) => route('btc.team', array_merge(request()->except('page'), $extra));
@endphp
<style>
    .btc-small td, .btc-small th { font-size: .78rem; }
    td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
</style>
<div class="page-content"><div class="container-fluid xe-screen btc-ui">
    @include('admin.btc.pages._nav', ['title' => 'My Team BTC', 'icon' => 'ri-team-line',
        'sub' => ($mgrName ? $mgrName.' · ' : '').'BTC requests of the people who report to you, with stage and who each is waiting for - latest first'])

    {{-- BTC-TEAM-UI-01 (28 Nov 2026): one toolbar - who is in the view (segmented), how many, and (admin) whose team --}}
    <div class="btc-teambar">
        <div class="btc-seg" role="group" aria-label="Team in this view">
            <a href="{{ $q(['scope' => 'direct', 'member' => null]) }}" class="{{ $scope === 'direct' ? 'on' : '' }}" aria-current="{{ $scope === 'direct' ? 'page' : 'false' }}"><i class="ri-user-follow-line"></i>Direct reports</a>
            <a href="{{ $q(['scope' => 'all', 'member' => null]) }}" class="{{ $scope === 'all' ? 'on' : '' }}" aria-current="{{ $scope === 'all' ? 'page' : 'false' }}"><i class="ri-organization-chart"></i>All levels below</a>
        </div>
        <div class="btc-teambar-stats">
            <span class="btc-stat"><b>{{ number_format($teamSize) }}</b> {{ $teamSize === 1 ? 'person' : 'people' }} in this view</span>
            <span class="btc-stat {{ $withCases ? 'btc-stat--on' : '' }}"><b>{{ number_format($withCases) }}</b> with BTC requests</span>
        </div>
        @if ($isAdmin)
            <form method="get" class="btc-teambar-mgr" role="search" aria-label="View another manager's team">
                <input type="hidden" name="scope" value="{{ $scope }}">
                <label for="btcMgr">Manager (employee ID)</label>
                <div class="btc-inline"><input type="number" id="btcMgr" name="mgr" value="{{ $mgr }}" class="form-control form-control-sm"><button class="xe-btn xe-btn-blue">Show</button></div>
            </form>
        @endif
    </div>

    <div class="row g-2 mb-3">
        @foreach ([
            ['Requests', number_format($kpi['requests']), '₹'.$inr($kpi['value']).' value'],
            ['Open', number_format($kpi['open']), $kpi['old'].' raised over 30 days ago'],
            ['Waiting for you / manager', number_format($kpi['with_manager']), 'manager approval'],
            ['Billed, not paid', '₹'.$inr($kpi['pending']), 'with Finance'],
            ['Paid', '₹'.$inr($kpi['paid']), 'to vendors'],
            ['Advance balance', '₹'.$inr($kpi['adv_balance']), 'held by vendors'],
        ] as [$l, $v, $s])
            <div class="col-6 col-md-4 col-xl-2"><div class="btc-kpi btc-kpi--sm"><div class="l">{{ $l }}</div><div class="v">{{ $v }}</div><div class="l">{{ $s }}</div></div></div>
        @endforeach
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-8">
            <section class="xe-section">
                <div class="xe-section-hdr"><span class="xe-section-title"><i class="ri-team-line"></i>Summary by {{ $scope === 'all' ? 'direct report and the people below them' : 'team member' }}</span></div>
                <div class="xe-section-body p-0"><div class="table-responsive"><table class="table table-sm table-hover mb-0 btc-small align-middle">
                    <thead><tr><th>{{ $scope === 'all' ? 'Branch (direct report)' : 'Team member' }}</th>@if ($scope === 'all')<th class="num">People</th>@endif<th class="num">Requests</th><th class="num">Open</th><th class="num">With manager</th><th class="num">Returned</th><th class="num">Value ₹</th><th class="num">Billed, not paid ₹</th><th class="num">Paid ₹</th><th class="num">Advance balance ₹</th></tr></thead>
                    <tbody>
                    @forelse ($summary as $r)
                        <tr>
                            <td><a href="{{ $q(['member' => $r['id']]) }}" title="Show only these requests">{{ $r['name'] }}</a></td>
                            @if ($scope === 'all')<td class="num">{{ $r['people'] }}</td>@endif
                            <td class="num">{{ $r['requests'] }}@if ($r['closed_out'])<div class="small text-muted">+{{ $r['closed_out'] }} cancelled</div>@endif</td>
                            <td class="num">{{ $r['open'] }}</td>
                            <td class="num">{!! $r['with_manager'] ? '<b>'.$r['with_manager'].'</b>' : '0' !!}</td>
                            <td class="num">{!! $r['returned'] ? '<span class="text-danger fw-semibold">'.$r['returned'].'</span>' : '0' !!}</td>
                            <td class="num">{{ $inr($r['value']) }}</td>
                            <td class="num">{{ $inr($r['pending']) }}</td>
                            <td class="num">{{ $inr($r['paid']) }}</td>
                            <td class="num">{{ $inr($r['adv_balance']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center text-muted py-3">Nobody {{ $scope === 'all' ? 'below you' : 'reporting directly to you' }} has raised a BTC request.@if ($scope === 'direct') <a href="{{ $q(['scope' => 'all']) }}">Show all levels below</a>@endif</td></tr>
                    @endforelse
                    </tbody>
                </table></div></div>
            </section>
        </div>
        <div class="col-xl-4">
            <section class="xe-section">
                <div class="xe-section-hdr"><span class="xe-section-title"><i class="ri-route-line"></i>By stage</span></div>
                <div class="xe-section-body p-0"><table class="table table-sm table-hover mb-0 btc-small">
                    <thead><tr><th>Stage</th><th>Waiting for</th><th class="num">Requests</th><th class="num">Value ₹</th></tr></thead>
                    <tbody>
                    @forelse ($stages as $st)
                        <tr><td><a href="{{ $q(['status' => $st['key']]) }}">{{ $st['label'] }}</a></td><td class="text-muted">{{ in_array($st['key'], ['paid', 'closed', 'cancelled', 'rejected'], true) ? '-' : $st['with'] }}</td><td class="num">{{ $st['count'] }}</td><td class="num">{{ $inr($st['value']) }}</td></tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-3">No requests.</td></tr>
                    @endforelse
                    </tbody>
                </table></div>
            </section>
        </div>
    </div>

    <form method="get" class="row g-2 align-items-end mb-2">
        <input type="hidden" name="scope" value="{{ $scope }}">@if ($isAdmin)<input type="hidden" name="mgr" value="{{ $mgr }}">@endif
        <div class="col-md-3"><input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Request ID, employee code or name, vendor, bill" aria-label="Search"></div>
        <div class="col-md-2"><select name="member" class="form-select form-select-sm" aria-label="Team member"><option value="">Whole team</option>@foreach ($summary as $r)<option value="{{ $r['id'] }}" @selected((string) request('member') === (string) $r['id'])>{{ $r['name'] }}</option>@endforeach</select></div>
        <div class="col-md-2"><select name="status" class="form-select form-select-sm" aria-label="Stage"><option value="">All stages</option>@foreach (config('btc.statuses') as $k => $l)@continue($k === 'draft')<option value="{{ $k }}" @selected(request('status') === $k)>{{ $l }}</option>@endforeach</select></div>
        <div class="col-md-2"><select name="route" class="form-select form-select-sm" aria-label="Request type"><option value="">All request types</option>@foreach ((array) config('btc.route_choices') as $rk => $rv)<option value="{{ $rk }}" @selected(request('route') === $rk)>{{ $rv[0] }}</option>@endforeach</select></div>
        <div class="col-md-2"><select name="show" class="form-select form-select-sm" aria-label="Open or all"><option value="">Open and finished</option><option value="open" @selected(request('show') === 'open')>Open only</option></select></div>
        <div class="col-md-3 d-flex gap-2"><button class="xe-btn xe-btn-blue">Filter</button><a class="xe-btn" href="{{ route('btc.team', ['scope' => $scope] + ($isAdmin ? ['mgr' => $mgr] : [])) }}">Clear</a><a class="xe-btn xe-btn-green" href="{{ route('btc.team.export', request()->query() + ['scope' => $scope] + ($isAdmin ? ['mgr' => $mgr] : [])) }}"><i class="ri-file-excel-2-line"></i>Excel</a></div>
    </form>
    {{-- BTC-GRID-01 (28 Nov 2026): advance requested / paid / balance and the invoice each in their own columns --}}
    <section class="xe-section"><div class="btc-grid-wrap">
        <table class="btc-grid">
            <thead>
                <tr class="btc-grp"><th class="btc-grp-none" colspan="9"></th><th class="btc-grp-none gs"></th><th class="gs" colspan="3">Advance ₹</th><th class="gs" colspan="2">Invoice</th><th class="btc-grp-none gs"></th></tr>
                <tr><th>Request ID</th><th>Requester</th><th>Request type</th><th>Category</th><th>Destination / location</th><th>Service date</th><th>Status</th><th>Pending with</th><th>Vendor</th>
                    <th class="num gs">Estimated ₹</th>
                    <th class="num gs">Requested</th><th class="num">Paid</th><th class="num">Balance</th>
                    <th class="gs">No.</th><th class="num">Amount ₹</th><th class="gs">Raised</th></tr>
            </thead>
            <tbody>
            @forelse ($rows as $c)
                @php $a = $c->advanceFigures(); $v = $via($c); $amt = $c->bill_amount ?: $c->booking_amount ?: $c->quotation_amount ?: $c->estimated_amount; @endphp
                <tr>
                    <td class="nw"><a href="{{ route('btc.index', ['case' => $c->id]) }}" class="fw-semibold">{{ $c->case_no }}</a></td>
                    <td>{{ $c->emp_code }} - {{ $c->emp_name }}<span class="sub">{{ $c->department_name }}{{ $v ? ' · via '.$v : '' }}</span></td>
                    {{-- BTC-REQTYPE-01 (1 Dec 2026, testing point 59) --}}
                    <td class="nw">{{ $c->requestTypeBadge() }}</td>
                    <td>{{ $c->categoryLabel() }}</td>
                    <td>{{ $c->destination() ?: '-' }}</td>
                    <td class="nw">{{ $c->serviceDates() ?: '-' }}</td>
                    <td class="nw">{{ $c->statusPill() }}</td>
                    <td>{{ in_array($c->status, ['closed', 'cancelled', 'rejected'], true) ? '-' : $c->pendingWith() }}</td>
                    <td>{{ $c->vendor_name ?: '-' }}</td>
                    <td class="num gs {{ $c->estimatedValue() ? '' : 'zero' }}">{{ $c->estimatedValue() ? $inr($c->estimatedValue()) : '-' }}</td>
                    @if ($a['requested'] > 0)
                        <td class="num gs">{{ $inr($a['requested']) }}</td>
                        <td class="num {{ $a['paid'] > 0 ? '' : 'zero' }}">{{ $a['paid'] > 0 ? $inr($a['paid']) : '-' }}</td>
                        <td class="num {{ $a['balance'] > 0.5 ? 'due' : 'zero' }}">{{ $a['balance'] > 0.5 ? $inr($a['balance']) : '-' }}</td>
                    @else
                        <td class="num gs zero">-</td><td class="num zero">-</td><td class="num zero">-</td>
                    @endif
                    <td class="gs nw">{{ $c->bill_no ?: '-' }}</td>
                    <td class="num {{ $amt ? '' : 'zero' }}">{{ $amt ? $inr($amt) : '-' }}</td>
                    <td class="gs nw">{{ optional($c->created_at)->format('d-m-Y') }}</td>
                </tr>
            @empty
                <tr><td colspan="16" class="text-center text-muted py-3">No requests match.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div></section>
    @include('admin.btc.pages._pager')
</div></div>
@endsection
