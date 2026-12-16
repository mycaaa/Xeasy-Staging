{{-- BTC-REQ-03 (16 Nov 2026): BTC menu architecture - one bar of pages, each shown only with its permission.
     BTC-UI-01 (26 Nov 2026, testing point 22): the pages in groups; the bill pipeline as numbered steps with the bills
     waiting at each (the same queues as before - only the presentation changed) --}}
@php
    $u = auth()->user();
    $can = fn ($p) => $u && ($u->can('btc.admin') || collect(explode('|', $p))->contains(fn ($x) => $u->can($x)));
    // BTC-DASH-58 (1 Dec 2026, testing point 58): the menu in five groups - Request management, Booking & advances,
    // Bill to payment (numbered steps), Monitoring & control, Configuration; same pages and permissions as before
    $groups = [
        'Request management' => [
            ['btc.index', 'BTC Request', 'ri-file-list-3-line', null, 'mine'],   // BTC-REQ-14
            ['btc.team', 'My Team BTC', 'ri-team-line', 'team', null],   // BTC-TEAM-01: shown to reporting managers
            ['btc.register', 'Request Register', 'ri-list-check-2', 'btc.register|btc.audit', null],
        ],
        'Booking & advances' => [
            ['btc.booking', 'Admin Booking Queue', 'ri-hotel-line', 'btc.booking', 'booking'],
            ['btc.advance-approval', 'Finance Advance Approval', 'ri-hand-coin-line', 'btc.fin_approver|btc.advance|btc.audit', 'adv_approval'],
            ['btc.advances', 'Advance Request & Processing', 'ri-hand-coin-line', 'btc.advance|btc.finance', null],
        ],
        'Monitoring & control' => [
            ['btc.dashboard', 'Dashboard', 'ri-dashboard-3-line', null, null],   // BTC-DASH-ROLE-01: everyone, figures by role
            ['btc.exceptions', 'Exception Queue', 'ri-error-warning-line', 'btc.exceptions|btc.audit|btc.finance|btc.checker|btc.bill_upload|btc.verifier|btc.fin_approver', null],   // BTC-EXC-01
            ['btc.dashboard#btdAnalysis', 'Reports & Analytics', 'ri-bar-chart-box-line', null, null],
            ['btc.focus.history', 'Focus Export History', 'ri-history-line', 'btc.finance|btc.treasury|btc.fin_approver|btc.verifier|btc.audit', null],   // point 96 section 24
            ['btc.bp.index', 'Boarding Pass Reconciliation', 'ri-flight-takeoff-line', 'btc.finance|btc.dms|btc.verifier|btc.audit', null],   // point 97
        ],
        'Configuration' => [
            ['btc.access', 'Roles & Access', 'ri-shield-user-line', 'btc.access', null],
            ['btc.settings', 'BTC Settings', 'ri-settings-3-line', 'btc.configure', null],   // BTC-CONF-01
        ],
    ];
    // pending counts beside the menu items (what waits for this user)
    $navN = [];
    try {
        $cid = (int) session('company_id', 1);
        $navN['mine'] = $u && $u->employee_id ? \App\Models\BtcCase::where('company_id', $cid)->whereIn('status', ['pending_manager', 'class_approval'])->where('manager_id', (int) $u->employee_id)->count() : 0;
        if ($can('btc.booking')) {
            $navN['booking'] = \App\Models\BtcCase::where('company_id', $cid)->where('status', 'booking_requested')->count();
        }
        if ($can('btc.fin_approver|btc.advance|btc.audit')) {
            $navN['adv_approval'] = \App\Models\BtcCase::where('company_id', $cid)->where('status', 'advance_requested')->count();
        }
    } catch (\Throwable $e) {
        $navN = [];
    }
    // BTC-V2 / BTC-SCAN-01 / BTC-FLOW-18: Scanner -> Receipt Confirmation -> Punch Screen (Focus Export) -> Finance level
    // verification -> Payment approval -> Treasury; the number shows the bills waiting at the step
    $pipe = [
        ['btc.scanner', 'Scanner', 'btc.dms|btc.bill_upload|btc.finance', []],
        // BTC-96-01 (12 Dec 2026, testing point 96 / 75): DMS hands over -> Finance confirms receipt -> Punch Screen (bill
        // type and punching together; the separate Classification step is gone)
        ['btc.receipt', 'Receipt Confirmation', 'btc.bill_upload|btc.finance|btc.audit', ['pending_receipt']],
        ['btc.punch', 'Punch Screen', 'btc.bill_upload|btc.finance', ['scanned', 'bill_submitted']],
        ['btc.verifier', 'Finance Level Verification', 'btc.verifier|btc.audit', ['extracted']],
        ['btc.approval', 'Payment Approval & Advance Adjustment', 'btc.fin_approver|btc.audit', ['focus_done', 'finance_verified']],
        // point 111 part B (16 Dec 2026): the Instructed Payment List (as the Employee Expense Treasury) once DB update 0051 is in
        [\App\Services\Btc\BtcTreasury::ready() ? 'btc.treasury.instructed' : 'btc.treasury', 'Treasury Payment', 'btc.treasury|btc.audit', ['fin_approved']],
    ];
    $pipe = array_values(array_filter($pipe, fn ($p) => $can($p[2])));
    $waiting = [];
    if ($pipe) {
        try {
            $waiting = \App\Models\BtcCase::where('company_id', (int) session('company_id', 1))->where('on_hold', false)
                ->whereIn('status', collect($pipe)->pluck(3)->flatten()->all())->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all();
        } catch (\Throwable $e) {
            $waiting = [];
        }
    }
@endphp
<link rel="stylesheet" href="{{ asset('assets/css/btc-ui.css') }}?v=20261201a">
<script src="{{ asset('assets/js/btc-grid.js') }}?v=20261128b" defer></script>{{-- BTC-GRID-02: sort / rows per page --}}
<div class="xe-topbar">
    <div>
        <h1 class="xe-title"><i class="{{ $icon ?? 'ri-bill-line' }}"></i>{{ $title }}</h1>
        @isset($sub)<div class="xe-sub">{{ $sub }}</div>@endisset
    </div>
    {{-- BTC-TOP-01 (28 Nov 2026): the page's actions and "New BTC Requirement" sit on the title line, right-aligned --}}
    <div class="xe-actions btc-top-actions">
        @isset($actionsView)@include($actionsView)@endisset
        @unless (request()->routeIs('btc.index'))   {{-- the BTC Request page has its own "New BTC case" button --}}
            <a href="{{ route('btc.index') }}#new" class="xe-btn xe-btn-main btc-nav-new"><i class="ri-add-line"></i>New BTC Requirement</a>
        @endunless
    </div>
</div>
<div class="text-end" style="margin:-6px 0 4px"><button type="button" class="btn btn-link btn-sm p-0 small" id="btcNavToggle" aria-controls="btcNav" aria-expanded="true"><i class="ri-menu-fold-line"></i> <span>Hide BTC menu</span></button></div>
<nav class="btc-nav" id="btcNav" aria-label="BTC pages">
    @foreach ($groups as $gName => $pages)
        @php
            $shown = array_filter($pages, fn ($p) => $p[3] === null || ($p[3] === 'team' ? \App\Http\Controllers\admin\BtcPagesController::hasTeam() || $can('btc.admin') : $can($p[3])));
        @endphp
        @if ($shown)
            <div class="btc-nav-group">
                <span class="btc-nav-name">{{ $gName }}</span>
                <div class="btc-nav-row">
                    @foreach ($shown as [$route, $label, $ic, , $nk])
                        @php [$rn, $hash] = array_pad(explode('#', $route, 2), 2, null); $act = request()->routeIs($rn) && ! $hash; $n = $nk ? (int) ($navN[$nk] ?? 0) : 0; @endphp
                        <a href="{{ route($rn).($hash ? '#'.$hash : '') }}" class="{{ $act ? 'active' : '' }}" @if ($act) aria-current="page" @endif><i class="{{ $ic }}"></i>{{ $label }}@if ($n)<span class="btc-step-n" title="{{ $n }} waiting">{{ $n }}</span>@endif</a>
                    @endforeach
                </div>
            </div>
        @endif
        @if ($loop->index === 1 && $pipe)
            <div class="btc-nav-group">
                <span class="btc-nav-name">Bill to payment</span>
                <div class="btc-pipe">
                    @foreach ($pipe as $i => [$route, $label, , $sts])
                        @php $n = array_sum(array_map(fn ($s) => (int) ($waiting[$s] ?? 0), $sts)); @endphp
                        <a href="{{ route($route) }}" class="{{ request()->routeIs($route) ? 'active' : '' }}" @if (request()->routeIs($route)) aria-current="page" @endif
                           title="{{ $sts ? $n.' at this step' : '' }}"><span class="btc-step-no">{{ $i + 1 }}</span>{{ $label }}@if ($n)<span class="btc-step-n" aria-label="{{ $n }} at this step">{{ $n }}</span>@endif</a>
                    @endforeach
                </div>
            </div>
        @endif
    @endforeach
</nav>
<script>
    // BTC-DASH-58: the BTC menu can be folded away (remembered in this browser)
    (function () { const KEY = 'xeasy.btc.nav.hidden', nav = document.getElementById('btcNav'), b = document.getElementById('btcNavToggle');
        const set = h => { nav.style.display = h ? 'none' : ''; b.setAttribute('aria-expanded', h ? 'false' : 'true'); b.querySelector('span').textContent = h ? 'Show BTC menu' : 'Hide BTC menu'; };
        let h = false; try { h = localStorage.getItem(KEY) === '1'; } catch (e) {} set(h);
        b.addEventListener('click', () => { h = !h; set(h); try { localStorage.setItem(KEY, h ? '1' : '0'); } catch (e) {} }); })();
</script>
@if (session('success'))<div class="alert alert-success py-2 small">{{ session('success') }}</div>@endif
@if (session('error'))<div class="alert alert-danger py-2 small">{{ session('error') }}</div>@endif
@if (isset($errors) && $errors->any())<div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>@endif
