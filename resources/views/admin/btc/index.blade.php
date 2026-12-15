@extends('layouts.app')

@section('title', 'Bill To Company (BTC)')

@section('content')
{{-- BTC-01: Bill To Company process (config/btc.php) --}}
<style>
    #btcPassengers.btc-noelig .btc-pxelw { display: none; }   /* BTC-VEH-01: no class eligibility for a hired vehicle */
    .btc-tabs .nav-link { font-size: 12px; padding: 6px 12px; }
    .btc-table td, .btc-table th { font-size: 12px; vertical-align: middle; }
    .btc-flow { font-size: 11px; color: #6b7280; }
    .btc-step { display: inline-block; padding: 2px 8px; border-radius: 10px; background: #eef2ff; margin: 2px 0; }
    .btc-step.done { background: #dcfce7; } .btc-step.now { background: #dde6ff; color: #1e3a8a; }
    .btc-log { font-size: 11px; border-left: 2px solid #c7d2fe; padding-left: 8px; margin-bottom: 6px; }
    .btc-label { font-size: 11px; color: #6b7280; margin-bottom: 0; }
    .btc-val { font-size: 13px; }
</style>
<div class="page-content">
    <div class="container-fluid xe-screen btc-ui btc-req">
        {{-- BTC-UI-01 (26 Nov 2026, testing point 22): the same page bar and BTC menu as every BTC screen; the buttons stay --}}
        @include('admin.btc.pages._nav', ['title' => 'BTC Request', 'icon' => 'ri-bill-line', 'actionsView' => 'admin.btc._index-actions',
            'sub' => $showFlow ? 'Requirement → admin booking or advance → bill in Xeasy → punch and Focus export → Finance verification → Finance approval → Treasury payment → closure' : 'Your Bill To Company requests and the ones waiting for your approval'])
        {{-- BTC-MYREQ-01 (27 Nov 2026, testing point 32): summary cards (click to filter), one filter bar, a short list with
             one-word status / department / payment; route, category, booking, advance and invoice are in View details --}}
        <div class="btc-sum" id="btcSum" role="group" aria-label="Filter by summary">
            <button type="button" class="btc-sum-card active" data-sum="all"><span class="btc-sum-n" data-n="all">0</span><span class="btc-sum-l">Total requests</span></button>
            <button type="button" class="btc-sum-card btc-sum--wait" data-sum="open"><span class="btc-sum-n" data-n="open">0</span><span class="btc-sum-l">Pending</span></button>
            <button type="button" class="btc-sum-card btc-sum--done" data-sum="Completed"><span class="btc-sum-n" data-n="Completed">0</span><span class="btc-sum-l">Completed</span></button>
            <button type="button" class="btc-sum-card btc-sum--back" data-sum="Rejected"><span class="btc-sum-n" data-n="Rejected">0</span><span class="btc-sum-l">Rejected</span></button>
        </div>
        <div class="card btc-req-card">
            @if (count($tabs) > 1)
            <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <ul class="nav nav-pills btc-tabs xe-seg" id="btcTabs">
                    @foreach ($tabs as $k => $label)
                        <li class="nav-item"><a class="nav-link {{ $loop->first ? 'active' : '' }}" href="#" data-tab="{{ $k }}">{{ $label }}</a></li>
                    @endforeach
                </ul>
                <select class="form-select form-select-sm" id="btcApFilter" style="width:170px;display:none" aria-label="Approvals to show">
                    <option value="pending">Pending with me</option><option value="approved">Approved by me</option><option value="rejected">Rejected / returned by me</option><option value="all">All</option>
                </select>
            </div>
            @else
                <ul class="d-none" id="btcTabs">@foreach ($tabs as $k => $label)<li><a class="nav-link active" href="#" data-tab="{{ $k }}">{{ $label }}</a></li>@endforeach</ul>
            @endif
            <form class="btc-filters" id="btcFilters" autocomplete="off">
                <div class="btc-f btc-f--search"><label for="btcSearch">Search</label>
                    <div class="btc-search"><i class="ri-search-line" aria-hidden="true"></i><input type="search" class="form-control form-control-sm" id="btcSearch" placeholder="Case ID, employee code or name, vendor, bill no., PNR"></div></div>
                <div class="btc-f"><label for="btcFStatus">Status</label><select class="form-select form-select-sm" id="btcFStatus"><option value="">All</option>
                    @foreach (['Draft', 'Pending', 'Returned', 'Verified', 'Completed', 'Rejected', 'Cancelled'] as $st)<option>{{ $st }}</option>@endforeach</select></div>
                <div class="btc-f"><label for="btcFType">Request type</label><select class="form-select form-select-sm" id="btcFType"><option value="">All request types</option>
                    @foreach ((array) config('btc.route_choices') as $rk => $rv)<option value="{{ $rk }}">{{ $rv[0] }}</option>@endforeach</select></div>
                <div class="btc-f"><label for="btcFWith">Pending with</label><select class="form-select form-select-sm" id="btcFWith"><option value="">All</option></select></div>
                <div class="btc-f"><label for="btcFCat">Category</label><select class="form-select form-select-sm" id="btcFCat"><option value="">All</option>
                    @foreach (config('btc.categories') as $ck => $cv)<option value="{{ $ck }}">{{ $cv['label'] ?? $ck }}</option>@endforeach</select></div>
                <div class="btc-f"><label for="btcFFrom">Raised from</label><input type="date" class="form-control form-control-sm" id="btcFFrom"></div>
                <div class="btc-f"><label for="btcFTo">to</label><input type="date" class="form-control form-control-sm" id="btcFTo"></div>
                <div class="btc-f btc-f--btns"><button type="submit" class="btn btn-sm btn-primary"><i class="ri-search-line"></i> Search</button>
                    <button type="button" class="btn btn-sm btn-light" id="btcReset">Reset</button>
                    {{-- BTC-REQTYPE-01 (point 59): choose the columns (kept in this browser) --}}
                    <div class="dropdown d-inline-block"><button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><i class="ri-layout-column-line"></i> Columns</button>
                        <div class="dropdown-menu dropdown-menu-end p-2 small" id="btcCols" style="min-width:210px"></div></div></div>
            </form>
            <div class="btc-req-scroll">
                <table class="table table-sm table-hover btc-table btc-req-table mb-0" data-own-sort>
                    <thead><tr id="btcHead"></tr></thead>
                    <tbody id="btcRows"><tr><td colspan="16" class="text-center text-muted py-4">Loading…</td></tr></tbody>
                </table>
            </div>
            <div class="btc-pager">
                <span id="btcPageInfo" aria-live="polite"></span>
                <div class="d-flex align-items-center gap-2">
                    <label class="small text-muted mb-0" for="btcPageSize">Rows</label>
                    <select class="form-select form-select-sm" id="btcPageSize" style="width:auto"><option>10</option><option selected>25</option><option>50</option><option>100</option></select>
                    <nav aria-label="Pages"><ul class="pagination pagination-sm mb-0" id="btcPages"></ul></nav>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- New case --}}
<div class="modal fade" id="btcNewModal" tabindex="-1">
    <div class="modal-dialog modal-lg"><div class="modal-content">
        <form id="btcNewForm" enctype="multipart/form-data" autocomplete="off">
            <div class="modal-header py-2"><h6 class="modal-title">New BTC case</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <div class="row g-2">
                    {{-- BTC-REQ-03: two clear choices (C only for the BTC admin) --}}
                    <div class="col-12">
                        <label class="btc-label">Request type</label>
                        <div class="row g-2">
                            @foreach ($routes as $k => $l)
                                <div class="col-md-{{ count($routes) > 2 ? 4 : 6 }}">
                                    <label class="border rounded p-2 d-block h-100 btc-choice" style="cursor:pointer">
                                        <input type="radio" class="form-check-input me-1 btc-route-radio" name="route" value="{{ $k }}" {{ $loop->first ? 'checked' : '' }}>
                                        <strong>{{ $routeChoices[$k][0] ?? $l }}</strong>
                                        <div class="small text-muted mt-1">{{ $routeChoices[$k][1] ?? '' }}</div>
                                    </label>
                                </div>
                            @endforeach
                        </div>
                        <input type="hidden" id="btcRoute" value="{{ array_key_first($routes) }}">
                    </div>
                    <div class="col-12 small text-primary" id="btcBookMinHint" style="display:none"><i class="ri-calendar-event-line"></i> Admin booking: choose a date on or after <b>{{ \App\Services\Btc\BtcCalendar::earliestBookingDate()->format('d-m-Y') }}</b> (at least {{ \App\Services\Btc\BtcCalendar::leadDays() }} working days' notice).</div>
                    <div class="col-12 small text-muted">Raised for: <strong id="btcFor">{{ auth()->user()->name }}</strong> · {{ session('company_name', 'VNR Seeds') }} · department from HR</div>
                    <div class="col-md-6"><label class="btc-label">Category</label>
                        <select class="form-select form-select-sm" name="category" id="btcCategory">@foreach ($categories as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                    {{-- BTC-REQ-25 (19 Nov 2026): no "Employee (Admin raising for someone)" field; purpose from a list --}}
                    <div class="col-md-6 btc-notrip"><label class="btc-label">Location</label><input class="form-control form-control-sm" name="location"></div>
                    {{-- BTC-TRIP-01 (25 Nov 2026, testing points 20 / 21): Air / Train - from / to and one-way or round trip --}}
                    <div class="col-md-3 btc-trip"><label class="btc-label" for="btcFrom">Travel from <span class="text-danger">*</span></label><input class="form-control form-control-sm" name="travel_from" id="btcFrom" maxlength="100" placeholder="e.g. Raipur"></div>
                    <div class="col-md-3 btc-trip"><label class="btc-label" for="btcTo">Travel to <span class="text-danger">*</span></label><input class="form-control form-control-sm" name="travel_to" id="btcTo" maxlength="100" placeholder="e.g. Delhi"></div>
                    <div class="col-md-6"><label class="btc-label" for="btcPurpose">Purpose / business requirement</label>
                        <select class="form-select form-select-sm" name="purpose" id="btcPurpose" required><option value="">— choose —</option>@foreach ($purposes as $p)<option value="{{ $p }}">{{ $p }}</option>@endforeach</select></div>
                    <div class="col-md-3 btc-notrip"><label class="btc-label" id="btcSvcFromL">Activity date (from)</label><input type="date" class="form-control form-control-sm" name="service_from"></div>
                    <div class="col-md-3 btc-notrip"><label class="btc-label" id="btcSvcToL">Activity date (to)</label><input type="date" class="form-control form-control-sm" name="service_to"></div>
                    <div class="col-md-4 btc-trip btc-triptype"><label class="btc-label">Trip type</label><div>
                        <label class="me-3"><input type="radio" class="form-check-input me-1" name="trip_type" value="one_way" checked> One-way</label>
                        <label><input type="radio" class="form-check-input me-1" name="trip_type" value="round_trip"> Round-trip</label></div></div>
                    <div class="col-md-3 btc-trip"><label class="btc-label" for="btcGo">Travel date (onward) <span class="text-danger">*</span></label><input type="date" class="form-control form-control-sm" name="travel_date" id="btcGo"></div>
                    <div class="col-md-3 btc-trip btc-return"><label class="btc-label" for="btcRet">Return travel date <span class="text-danger">*</span></label><input type="date" class="form-control form-control-sm" name="return_date" id="btcRet"></div>
                    {{-- BTC-VEH-01 (27 Nov 2026, testing point 36): Hired vehicle - pickup time and vehicle type --}}
                    <div class="col-md-2 btc-veh"><label class="btc-label" for="btcPickup">Pickup time <span class="text-danger">*</span></label><input type="time" class="form-control form-control-sm" name="pickup_time" id="btcPickup"></div>
                    <div class="col-md-2 btc-veh"><label class="btc-label" for="btcVehType">Vehicle type <span class="text-danger">*</span></label><select class="form-select form-select-sm" name="vehicle_type" id="btcVehType"><option value="">— choose —</option>@foreach ((array) config('btc.vehicle_types', ['Sedan', 'SUV']) as $vt)<option>{{ $vt }}</option>@endforeach</select></div>
                    {{-- BTC-REQ-20 (17 Nov 2026): who goes - number of pax, employees (code / name) and guests --}}
                    {{-- BTC-BUS-01 (26 Nov 2026, testing point 27): Bus - booking for Self / Team + Guest, passengers, class by eligibility --}}
                    <div class="col-md-3 btc-bus"><label class="btc-label" for="btcBookFor">Booking for <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm" name="booking_for" id="btcBookFor"><option value="">— choose —</option><option value="self">Self</option><option value="team">Team + Guest</option></select></div>
                    <div class="col-md-6 btc-bus btc-self"><label class="btc-label">Passenger (you)</label><div class="small fw-semibold pt-1" id="btcSelfInfo">—</div></div>
                    <div class="col-md-2 btc-bus btc-team"><label class="btc-label" for="btcBusPax">Total PAX <span class="text-danger">*</span></label><input type="number" min="1" max="50" class="form-control form-control-sm" id="btcBusPax" placeholder="e.g. 4"></div>
                    <div class="col-12 btc-bus btc-team"><div id="btcPassengers"></div></div>
                    <div class="col-md-3 btc-bus btc-classw"><label class="btc-label" for="btcClass">Travel class <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm" name="travel_class" id="btcClass"><option value="">— choose —</option></select><div class="form-text" id="btcClassHint"></div></div>
                    {{-- BTC-PAX-01 (26 Nov 2026, testing point 24): No. of pax as a list to pick from (it was a bare number box) --}}
                    <div class="col-md-2 btc-nobus"><label class="btc-label" for="btcPax">No. of pax</label><select class="form-select form-select-sm" name="pax_count" id="btcPax">@for ($i = 1; $i <= 100; $i++)<option value="{{ $i }}">{{ $i }}</option>@endfor</select></div>
                    <div class="col-md-6 btc-nobus"><label class="btc-label d-flex justify-content-between">Employees (code or name)
                            <button type="button" class="btn btn-link btn-sm p-0" id="btcMyTeamBtn"><i class="ri-team-line"></i> Show My Team</button></label>
                        <select class="form-select form-select-sm" name="travellers[]" id="btcTravellers" multiple></select>
                        <div id="btcMyTeamInline" class="border rounded p-2 mt-1 small" style="display:none;max-height:180px;overflow:auto"></div></div>
                    <div class="col-md-4 btc-nobus"><label class="btc-label" for="btcGuests">Guests (names, comma-separated)</label><input class="form-control form-control-sm" name="guests" id="btcGuests" maxlength="500" placeholder="e.g. Dealer Ram Kumar, Farmer Suresh"></div>
                    {{-- 8 Dec 2026 (point 81): are you one of the persons? every declared PAX must be named --}}
                    <div class="col-12 btc-nobus"><div class="d-flex flex-wrap align-items-center gap-3 small">
                        <span class="btc-label mb-0">Are you one of the persons? <span class="text-danger">*</span></span>
                        <div class="form-check form-check-inline mb-0"><input class="form-check-input" type="radio" name="self_included" id="btcSelfY" value="1"><label class="form-check-label" for="btcSelfY">Yes - I am included</label></div>
                        <div class="form-check form-check-inline mb-0"><input class="form-check-input" type="radio" name="self_included" id="btcSelfN" value="0"><label class="form-check-label" for="btcSelfN">No - I am not included</label></div>
                        <span id="btcPaxTally" class="ms-auto"></span>
                    </div></div>
                    <div class="col-md-3 btc-nota"><label class="btc-label">Estimated amount (₹)</label><input type="number" step="0.01" min="0" max="9999999.99" class="form-control form-control-sm" name="estimated_amount"></div>
                    <div class="col-md-6 btc-nota"><label class="btc-label">Vendor</label>
                        <select class="form-select form-select-sm" name="vendor_id" id="btcVendor"><option value="">— new / not listed —</option></select>
                        <div class="form-text" id="btcVendorHint"></div></div>
                    <div class="col-md-6 btc-newvendor btc-nota"><label class="btc-label">New vendor name (<a href="https://connect.vnrin.in/register" target="_blank" rel="noopener">for registration click here</a>)</label><input class="form-control form-control-sm" name="vendor_name"></div>
                    <div class="col-md-6 btc-newvendor btc-nota"><label class="btc-label">New vendor GSTIN</label><input class="form-control form-control-sm" name="vendor_gstin" maxlength="20"></div>
                    {{-- point 107 (15 Dec 2026): item-wise estimate (hotel, food, board room, projector ...) --}}
                    <div class="col-12 btc-est" style="display:none"><button type="button" class="btn btn-sm btn-outline-primary" id="btcEstBtn"><i class="ri-list-check-2"></i> Item-wise estimate</button>
                        <span class="small text-muted ms-2" id="btcEstSum"></span><input type="hidden" name="estimate_items" id="btcEstItems"></div>
                    <div class="col-md-4 btc-b"><label class="btc-label">Quotation amount (₹)</label><input type="number" step="0.01" min="0" max="9999999.99" class="form-control form-control-sm" name="quotation_amount"></div>
                    <div class="col-md-4 btc-b"><label class="btc-label">Advance required (₹)</label><input type="number" step="0.01" min="0" max="9999999.99" class="form-control form-control-sm" name="advance_amount"></div>
                    <div class="col-md-4 btc-air btc-pnr"><label class="btc-label">PNR</label><input class="form-control form-control-sm" name="pnr" maxlength="20"></div>

                    <div class="col-12 btc-c"><hr class="my-1"><div class="btc-label fw-semibold">Final bill</div></div>
                    <div class="col-md-3 btc-c"><label class="btc-label">Bill no.</label><input class="form-control form-control-sm" name="bill_no"></div>
                    <div class="col-md-3 btc-c"><label class="btc-label">Bill date</label><input type="date" class="form-control form-control-sm" name="bill_date" max="{{ now()->toDateString() }}"></div>
                    <div class="col-md-2 btc-c"><label class="btc-label">Taxable ₹</label><input type="number" step="0.01" min="0" max="9999999.99" class="form-control form-control-sm" name="taxable_amount"></div>
                    <div class="col-md-2 btc-c"><label class="btc-label">GST ₹</label><input type="number" step="0.01" min="0" max="9999999.99" class="form-control form-control-sm" name="gst_amount"></div>
                    <div class="col-md-2 btc-c"><label class="btc-label">Bill total ₹</label><input type="number" step="0.01" min="0" max="9999999.99" class="form-control form-control-sm" name="bill_amount"></div>
                    <div class="col-12"><label class="btc-label">Attachments</label>
                        <div id="btcFiles"></div>
                        <button type="button" class="btn btn-sm btn-link px-0" id="btcAddFile"><i class="ri-attachment-2"></i> Add file</button></div>
                    <div class="col-12"><label class="btc-label" for="btcRemarks">Remarks <span class="text-muted" id="btcRemarksHint"></span></label>
                        <textarea class="form-control form-control-sm" name="request_remarks" id="btcRemarks" rows="2" maxlength="1000"></textarea></div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-light" data-submit="0">Save draft</button>
                <button type="button" class="btn btn-sm btn-primary" data-submit="1">Submit</button>
            </div>
        </form>
    </div></div>
</div>
{{-- point 109 (15 Dec 2026): a manager's team of more than 10 - compact searchable list with tick boxes --}}
<div class="modal fade" id="btcTeamModal" tabindex="-1" aria-labelledby="btcTeamTitle" aria-hidden="true" style="z-index:1065"><div class="modal-dialog modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header py-2"><h6 class="modal-title" id="btcTeamTitle">My team</h6><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body py-2">
        <div class="d-flex gap-2 mb-2"><input class="form-control form-control-sm" id="btcTeamFind" placeholder="Search code or name" aria-label="Search team members">
            <button type="button" class="btn btn-sm btn-light text-nowrap" id="btcTeamAll">Tick shown</button></div>
        <div id="btcTeamList" class="small"></div>
    </div>
    <div class="modal-footer py-2"><span class="small text-muted me-auto" id="btcTeamCount"></span><button type="button" class="btn btn-sm btn-primary" id="btcTeamDone">Add ticked</button></div>
</div></div></div>
{{-- point 107 (15 Dec 2026): item-wise estimate --}}
<div class="modal fade" id="btcEstModal" tabindex="-1" aria-labelledby="btcEstTitle" aria-hidden="true" style="z-index:1065"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header py-2"><h6 class="modal-title" id="btcEstTitle">Item-wise estimate</h6><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body py-2">
        <table class="table table-sm align-middle mb-1"><thead><tr><th>Expense head / item</th><th class="text-end" style="width:9rem">Estimated ₹</th><th style="width:2rem"></th></tr></thead><tbody id="btcEstRows"></tbody>
            <tfoot><tr><th class="text-end">Total</th><th class="text-end" id="btcEstTotal">0.00</th><th></th></tr></tfoot></table>
        <datalist id="btcEstHeads"><option>Hotel</option><option>Food</option><option>Board Room</option><option>Projector</option><option>Sound system</option><option>Banner / printing</option><option>Transport</option><option>Gifts / kits</option></datalist>
        <button type="button" class="btn btn-sm btn-link px-0" id="btcEstAdd"><i class="ri-add-line"></i> Add item</button>
    </div>
    <div class="modal-footer py-2"><span class="small text-muted me-auto">The total goes into the estimated / quotation amount.</span><button type="button" class="btn btn-sm btn-primary" id="btcEstSave">Use this estimate</button></div>
</div></div></div>

<datalist id="btcVendorNames">@foreach ($vendors as $v)<option value="{{ $v['name'] }}"></option>@endforeach</datalist>

@include('admin.btc._casewin')
@include('admin.btc._review')
@endsection

@push('scripts')
<script>
    const BUS_CATS = @json((array) config('btc.passenger_categories', ['bus'])), BUS_RANK = @json((array) config('btc.bus_classes', []));
    const CLASS_CATS = @json((array) config('btc.class_categories', ['bus'])), VEH_CATS = @json((array) config('btc.vehicle_categories', ['vehicle']));   // BTC-VEH-01
    const ME = @json((int) (auth()->user()->employee_id ?? 0));
    let busElig = {};   // EmployeeID -> {code, name, eligible}
    const BTC_TONES = @json((array) config('btc.status_tones'));   // BTC-UI-01: colour family of the status pill
$(function () {
    const CSRF = $('meta[name="csrf-token"]').attr('content');
    const STATUS = @json($statuses);
    const TDS = @json($tdsSections);
    const NATURES = @json($tdsNatures ?? []); // BTC-TDS-01
    const NATURE_BY_CAT = @json($tdsNatureByCategory ?? []);
    const fmt = v => (v === null || v === undefined || v === '') ? '' : Number(v).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const esc = s => $('<div>').text(s ?? '').html();
    let tab = $('#btcTabs .nav-link.active').data('tab') || 'mine', timer;

    // BTC-MYREQ-01 (27 Nov 2026, testing point 32): the list is fetched once per tab / search; status, department,
    // category, dates, summary card and pages are applied here
    const SHORT_TONES = @json((array) config('btc.short_tones'));
    let all = [], page = 1, sum = 'all';
    const OPEN = ['Draft', 'Pending', 'Returned', 'Verified'];
    const own = () => tab === 'mine' || tab === 'approvals';   // the requester / manager view: one-word labels
    // BTC-REQTYPE-01 (1 Dec 2026, testing point 59): request type, estimate and advance requested apart, category,
    // destination, service date, pending days; columns can be hidden (kept in this browser)
    const COLS = [
        {k: 'case_no', l: 'Case ID', w: '8.5rem', on: 1, fixed: 1},
        {k: 'employee', l: 'Employee', w: '11rem', on: 1, emp: 1},
        {k: 'rtype_label', l: 'Request type', w: '10.5rem', on: 1},
        {k: 'category', l: 'Category', w: '7rem', on: 1},
        {k: 'destination', l: 'Destination / location', w: '10rem', on: 1},
        {k: 'service_ts', l: 'Service date', w: '8.5rem', on: 1},
        {k: 'vendor', l: 'Vendor', w: '10rem', on: 1},
        {k: 'purpose', l: 'Purpose', w: '11rem', on: 0},
        {k: 'estimated', l: 'Estimated amount (₹)', w: '8rem', on: 1, num: 1},
        {k: 'advance_req', l: 'Advance requested (₹)', w: '8rem', on: 1, num: 1},
        {k: 'status', l: 'Status', w: '8rem', on: 1},
        {k: 'with', l: 'Pending with', w: '8rem', on: 1},
        {k: 'pending_days', l: 'Pending days', w: '5.5rem', on: 1, num: 1},
        {k: 'payment_state', l: 'Payment status', w: '8.5rem', on: 1},
        {k: 'updated_ts', l: 'Last updated', w: '8rem', on: 0},
        {k: 'act', l: 'Action', w: '5.5rem', on: 1, fixed: 1, nosort: 1},
    ];
    const COL_KEY = 'xeasy.btc.req.cols';
    let shown = (() => { try { const v = JSON.parse(localStorage.getItem(COL_KEY) || 'null'); if (Array.isArray(v)) return v; } catch (e) {} return COLS.filter(c => c.on).map(c => c.k); })();
    // BTC-REQ-10: own requests - no employee column; point 108 (15 Dec 2026): the manager's approval list always shows the purpose
    const isOn = c => c.fixed || (c.k === 'purpose' && tab === 'approvals') || (shown.includes(c.k) && !(c.emp && tab === 'mine'));
    $('#btcCols').html(COLS.filter(c => !c.fixed).map(c => `<label class="d-flex align-items-center gap-2 py-1"><input type="checkbox" class="form-check-input m-0" value="${c.k}" ${shown.includes(c.k) ? 'checked' : ''}>${esc(c.l)}</label>`).join('')
        + '<button type="button" class="btn btn-link btn-sm p-0 mt-1" id="btcColsReset">Default columns</button>');
    $('#btcCols').on('change', 'input', function () { shown = $('#btcCols input:checked').map((i, el) => el.value).get(); try { localStorage.setItem(COL_KEY, JSON.stringify(shown)); } catch (e) {} draw(); });
    $('#btcCols').on('click', '#btcColsReset', function () { shown = COLS.filter(c => c.on).map(c => c.k); try { localStorage.removeItem(COL_KEY); } catch (e) {} $('#btcCols input').each(function () { this.checked = shown.includes(this.value); }); draw(); });
    let sortKey = null, sortDir = 1;
    function head() {
        $('#btcHead').html(COLS.filter(isOn).map(c => `<th ${c.nosort ? '' : `data-key="${c.k}" class="btc-sortable" tabindex="0"`} style="width:${c.w}" ${sortKey === c.k ? `aria-sort="${sortDir === 1 ? 'ascending' : 'descending'}"` : ''}>${esc(c.l)}</th>`).join(''));
        const w = COLS.filter(isOn).reduce((t, c) => t + parseFloat(c.w), 0);
        $('.btc-req-table').css('min-width', Math.max(900, Math.round(w * 15)) + 'px');
    }
    function load() {
        $('#btcRows').html('<tr><td colspan="16" class="text-center text-muted py-4">Loading…</td></tr>');
        $.get('{{ route('btc.data') }}', {tab: tab, search: $('#btcSearch').val(), ap: $('#btcApFilter').val()}, function (r) {
            all = r.data || [];
            $('#btcApFilter').toggle(tab === 'approvals');
            const withs = [...new Set(all.map(c => own() ? c.pending_dept : c.pending_with).filter(Boolean))].sort(), keep = $('#btcFWith').val();
            $('#btcFWith').html('<option value="">All</option>' + withs.map(w => `<option ${w === keep ? 'selected' : ''}>${esc(w)}</option>`).join(''));
            page = 1; draw();
        });
    }
    function filtered(skipSum) {
        const st = $('#btcFStatus').val(), w = $('#btcFWith').val(), cat = $('#btcFCat').val(), f = $('#btcFFrom').val(), t = $('#btcFTo').val(), rt = $('#btcFType').val();
        return all.filter(c => (!st || c.short_status === st) && (!w || (own() ? c.pending_dept : c.pending_with) === w) && (!cat || c.category_key === cat)
            && (!rt || c.rtype === rt)
            && (!f || (c.raised || '') >= f) && (!t || (c.raised || '') <= t)
            && (skipSum || sum === 'all' || (sum === 'open' ? OPEN.includes(c.short_status) : c.short_status === sum)));
    }
    // BTC-GRID-02 (28 Nov 2026): click a heading to sort the whole list (again to reverse); blanks always last
    const NUMK = ['estimated', 'advance_req', 'pending_days', 'updated_ts'];
    const sortVal = (c, k) => k === 'status' ? (own() ? c.short_status : c.status_label) : k === 'with' ? (own() ? c.pending_dept : c.pending_with)
        : NUMK.includes(k) ? (c[k] === null || c[k] === undefined || c[k] === '' ? null : Number(c[k])) : (c[k] ? String(c[k]).toLowerCase() : null);
    $('#btcHead').on('click keydown', 'th[data-key]', function (e) {
        if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return; e.preventDefault();
        const k = $(this).data('key'); sortDir = sortKey === k ? -sortDir : 1; sortKey = k;
        page = 1; draw();
    });
    const RT_CLASS = {admin_booking: 'btc-rt btc-rt--book', employee_advance: 'btc-rt btc-rt--adv'};
    const RT_ICON = {admin_booking: 'ri-calendar-check-line', employee_advance: 'ri-wallet-3-line'};
    const money = v => (v === null || v === undefined || v === '') ? '<span class="text-muted">—</span>' : fmt(v);
    function cell(c, k) {
        switch (k) {
            case 'case_no': return `<td class="fw-semibold text-nowrap">${esc(c.case_no)}</td>`;
            case 'employee': return `<td class="text-truncate" title="${esc(c.employee)}">${esc(c.employee)}</td>`;
            case 'rtype_label': return `<td>${c.rtype ? `<span class="${RT_CLASS[c.rtype]}"><i class="${RT_ICON[c.rtype]}" aria-hidden="true"></i>${esc(c.rtype_label)}</span>` : `<span class="btc-rt btc-rt--fin"><i class="ri-file-upload-line" aria-hidden="true"></i>${esc(c.rtype_label)}</span>`}</td>`;
            case 'category': return `<td class="text-truncate" title="${esc(c.category)}">${esc(c.category)}</td>`;
            case 'destination': return `<td class="text-truncate" title="${esc(c.destination)}">${esc(c.destination) || '<span class="text-muted">—</span>'}</td>`;
            case 'service_ts': return `<td class="text-nowrap btc-sub-d">${esc(c.service) || '<span class="text-muted">—</span>'}</td>`;
            case 'vendor': return `<td><div class="btc-vendor text-truncate" title="${esc(c.vendor)}">${esc(c.vendor) || '<span class="text-muted">—</span>'}</div></td>`;
            case 'purpose': return `<td class="text-truncate" title="${esc(c.purpose)}">${esc(c.purpose)}</td>`;
            case 'estimated': return `<td class="text-end btc-num">${money(c.estimated)}</td>`;
            case 'advance_req': return `<td class="text-end btc-num">${c.rtype === 'employee_advance' ? money(c.advance_req) : '<span class="text-muted" title="No advance on this request type">N/A</span>'}</td>`;
            case 'status': { const label = own() ? c.short_status : c.status_label, tone = own() ? (SHORT_TONES[c.short_status] || 'wait') : (BTC_TONES[c.status] || 'stop');
                return `<td><span class="btc-pill btc-pill--${tone}">${esc(label)}</span>${!own() && c.pending ? '<div class="btc-pending">' + esc(c.pending) + '</div>' : ''}</td>`; }
            case 'with': { const w = own() ? c.pending_dept : c.pending_with; return `<td>${w ? esc(w) : '<span class="text-muted">—</span>'}</td>`; }
            case 'pending_days': return `<td class="text-end btc-num ${c.pending_days > 7 ? 'text-danger' : ''}">${c.pending_days === null || c.pending_days === undefined ? '<span class="text-muted">—</span>' : c.pending_days}</td>`;
            case 'payment_state': return `<td>${c.payment_state ? `<span class="btc-pay btc-pay--${c.payment_state.replace(/\s/g, '').toLowerCase()}">${esc(c.payment_state)}</span>` : '<span class="text-muted">—</span>'}</td>`;
            case 'updated_ts': return `<td class="text-nowrap btc-sub-d">${esc(c.updated)}</td>`;
            case 'act': return `<td class="text-end"><button type="button" class="btn btn-sm ${c.my_approval ? 'btn-primary' : 'btn-outline-primary'} btc-view" aria-label="${c.my_approval ? 'Review' : 'View details of'} ${esc(c.case_no)}">${c.my_approval ? 'Review' : 'View'}</button></td>`;
        }
        return '<td></td>';
    }
    function draw() {
        head();
        if (sortKey) all.sort((a, b) => { const x = sortVal(a, sortKey), y = sortVal(b, sortKey);
            if (x === null && y === null) return 0; if (x === null) return 1; if (y === null) return -1;
            return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), 'en', {numeric: true})) * sortDir; });
        const base = filtered(true);
        $('[data-n="all"]').text(base.length);
        $('[data-n="open"]').text(base.filter(c => OPEN.includes(c.short_status)).length);
        ['Completed', 'Rejected'].forEach(k => $(`[data-n="${k}"]`).text(base.filter(c => c.short_status === k).length));
        const list = filtered(false), size = Number($('#btcPageSize').val()) || 25, pages = Math.max(1, Math.ceil(list.length / size));
        page = Math.min(page, pages);
        const cols = COLS.filter(isOn);
        const rows = list.slice((page - 1) * size, page * size).map(c => `<tr role="button" data-id="${c.id}">${cols.map(col => cell(c, col.k)).join('')}</tr>`).join('');
        $('#btcRows').html(rows || `<tr><td colspan="${cols.length}" class="text-center text-muted py-4">${all.length ? 'No requests match these filters.' : (tab === 'mine' ? 'You have no BTC requests yet. Use “New BTC case” to raise one.' : 'No cases')}</td></tr>`);
        $('#btcPageInfo').text(list.length ? `Showing ${(page - 1) * size + 1}–${Math.min(page * size, list.length)} of ${list.length}` : '');
        const li = (p, l, dis, act) => `<li class="page-item ${dis ? 'disabled' : ''} ${act ? 'active' : ''}"><a class="page-link" href="#" data-p="${p}">${l}</a></li>`;
        let pg = li(page - 1, '‹', page === 1);
        for (let p = 1; p <= pages; p++) if (p === 1 || p === pages || Math.abs(p - page) <= 1) pg += li(p, p, false, p === page); else if (Math.abs(p - page) === 2) pg += li(page, '…', true);
        $('#btcPages').html(pages > 1 ? pg + li(page + 1, '›', page === pages) : '');
        $('#btcSum .btc-sum-card').removeClass('active').filter(`[data-sum="${sum}"]`).addClass('active');
    }
    $('#btcPages').on('click', '.page-link', function (e) { e.preventDefault(); const p = Number($(this).data('p')); if (p >= 1) { page = p; draw(); } });
    $('#btcPageSize, #btcFStatus, #btcFType, #btcFWith, #btcFCat, #btcFFrom, #btcFTo').on('change', () => { page = 1; draw(); });
    $('#btcSum').on('click', '.btc-sum-card', function () { sum = $(this).data('sum'); page = 1; draw(); });
    $('#btcFilters').on('submit', function (e) { e.preventDefault(); load(); });
    $('#btcReset').on('click', function () { $('#btcFilters')[0].reset(); sum = 'all'; load(); });
    $('#btcApFilter').on('change', load);   // BTC-REQ-15
    $('#btcTabs').on('click', '.nav-link', function (e) { e.preventDefault(); $('#btcTabs .nav-link').removeClass('active'); $(this).addClass('active'); tab = $(this).data('tab'); load(); });
    load();

    // new case form
    function fileRow(kind) {
        // BTC-REQ-09 (17 Nov 2026): an admin booking request attaches only supporting papers and approvals
        const r = $('.btc-route-radio:checked').val() || $('#btcRoute').val();
        const kinds = r === 'admin_booking' ? ['supporting', 'approval'] : ['quotation','approval','bill','supporting','boarding_pass'];
        return `<div class="d-flex gap-2 mb-1"><select class="form-select form-select-sm" name="file_kinds[]" style="width:170px">
            ${kinds.map(k => `<option value="${k}" ${k===kind?'selected':''}>${k.replace('_',' ')}</option>`).join('')}</select>
            <input type="file" class="form-control form-control-sm" name="files[]" accept=".pdf,.jpg,.jpeg,.png"></div>`;
    }
    // BTC-FORM-02: one entry per vendor, only vendors of the chosen category
    const BTC_VENDORS = @json($vendors);
    const BTC_VENDOR_TYPES = @json($vendorTypesByCategory);
    function fillVendors() {
        const c = $('#btcCategory').val(), keep = $('#btcVendor').val();
        const want = BTC_VENDOR_TYPES[c] || [];
        const list = BTC_VENDORS.filter(v => !want.length || v.types.some(t => want.includes(t)));
        const dupName = {}; list.forEach(v => { dupName[v.name.toLowerCase()] = (dupName[v.name.toLowerCase()] || 0) + 1; });
        // BTC-VENDOR-SPEED-01 (17 Nov 2026): ~2,000 vendors were appended one <option> at a time (one DOM change each)
        // and could only be found by scrolling; now the list is built in one go and is searchable as you type
        const $s = $('#btcVendor');
        if ($s.data('select2')) $s.select2('destroy');
        $s.html('<option value="">— new / not listed —</option>' + list.map(v => '<option value="' + v.id + '">' + esc(v.name + (dupName[v.name.toLowerCase()] > 1 && v.gst ? ' · ' + v.gst : '')) + '</option>').join(''));
        $s.val(keep && list.some(v => String(v.id) === keep) ? keep : '');
        if ($.fn.select2) $s.select2({dropdownParent: $('#btcNewModal'), width: '100%', placeholder: 'Type to search the vendor', allowClear: true});
        $('#btcVendorHint').text(list.length + ' vendor(s) for this category - type to search');
    }
    $('#btcCategory').on('change', fillVendors); fillVendors();
    $(document).on('change', '.btc-route-radio', function () { $('#btcRoute').val(this.value); shape(); });
    function shape() {
        const r = $('.btc-route-radio:checked').val() || $('#btcRoute').val(), c = $('#btcCategory').val();
        $('.btc-choice').removeClass('border-primary bg-primary-subtle'); $('.btc-route-radio:checked').closest('.btc-choice').addClass('border-primary bg-primary-subtle');
        $('.btc-b').toggle(r === 'employee_advance'); $('.btc-c').toggle(r === 'direct_bill');
        $('.btc-air').toggle(c === 'air'); $('.btc-newvendor').toggle(!$('#btcVendor').val());
        // BTC-TRIP-01: Air / Train - from / to, trip type and journey dates in place of location and activity dates
        const trip = @json((array) config('btc.trip_categories', ['air', 'train'])).includes(c);
        $('.btc-trip').toggle(trip); $('.btc-notrip').toggle(!trip);
        if (trip) $('[name=location],[name=service_from],[name=service_to]').val(''); else $('[name=travel_from],[name=travel_to],[name=travel_date],[name=return_date]').val('');
        // BTC-VEH-01: Hired vehicle - one way (pickup -> destination) with pickup time and vehicle type
        $('#btcSvcFromL').text(c === 'hotel' ? 'Stay from' : 'Activity date (from)'); $('#btcSvcToL').text(c === 'hotel' ? 'Stay to' : 'Activity date (to)');   // BTC-HOTEL-37
        const veh = VEH_CATS.includes(c); $('.btc-veh').toggle(veh); $('.btc-triptype').toggle(trip && !veh);
        if (veh) $('[name=trip_type][value=one_way]').prop('checked', true); else $('[name=pickup_time],[name=vehicle_type]').val('');
        $('label[for=btcGo]').html((veh ? 'Travel date' : 'Travel date (onward)') + ' <span class="text-danger">*</span>');
        const rt = trip && !veh && $('[name=trip_type]:checked').val() === 'round_trip'; $('.btc-return').toggle(rt); if (!rt) $('[name=return_date]').val('');
        // BTC-BUS-01: Bus - booking for, passengers and class in place of pax / employees / guests
        const bus = BUS_CATS.includes(c), fr = $('#btcBookFor').val();
        $('.btc-bus').toggle(bus); $('.btc-nobus').toggle(!bus);
        $('.btc-self').toggle(bus && fr === 'self'); $('.btc-team').toggle(bus && fr === 'team');
        const classed = CLASS_CATS.includes(c); $('.btc-classw').toggle(bus && classed); $('#btcPassengers').toggleClass('btc-noelig', !classed); if (!classed) $('#btcClass').val('');
        if (bus) busClass();
        // BTC-REQ-09/11 (17 Nov 2026): admin booking - no estimate / vendor fields (the admin books)
        $('.btc-nota').toggle(r !== 'admin_booking');
        if (r === 'admin_booking') { $('#btcVendor').val('').trigger('change.select2'); $('[name=estimated_amount],[name=vendor_name],[name=vendor_gstin]').val(''); }
        // BTC-REQ-25: category shown as "Air" for both request types
        // BTC-REQ-25: PNR only for Air with "Advance Required" (the employee has the ticket); hidden for Admin Booking
        const pnr = c === 'air' && r === 'employee_advance'; $('.btc-pnr').toggle(pnr); if (!pnr) $('[name=pnr]').val('');
        $('#btcFiles').html(fileRow(r === 'employee_advance' ? 'quotation' : (r === 'direct_bill' ? 'bill' : 'supporting')));
        // point 110 (15 Dec 2026): Admin Booking Required - dates only after the minimum working-day notice
        const minD = r === 'admin_booking' ? BOOK_MIN : '';
        $('[name=travel_date],[name=service_from],[name=service_to],[name=return_date]').each(function () {
            if (minD) { $(this).attr('min', minD); if (this.value && this.value < minD) this.value = ''; } else if (this.name !== 'return_date') $(this).removeAttr('min');
        });
        $('#btcBookMinHint').toggle(r === 'admin_booking');
        // point 107: item-wise estimate for a meeting with an advance
        $('.btc-est').toggle(r === 'employee_advance');
        if (SHAPE_READY && r === 'employee_advance' && c === 'meeting' && !estItems().length && !$('#btcEstModal').hasClass('show')) openEst();
    }
    const BOOK_MIN = @json(\App\Services\Btc\BtcCalendar::earliestBookingDate()->toDateString());
    let SHAPE_READY = false;
    $('#btcCategory, #btcVendor').on('change', shape); $(document).on('change', '[name=trip_type]', shape); shape(); SHAPE_READY = true;
    $('#btcGo').on('change', function () { $('#btcRet').attr('min', this.value > (BOOK_MIN && $('#btcRoute').val() === 'admin_booking' ? BOOK_MIN : '') ? this.value : BOOK_MIN); });
    // ---- BTC-BUS-01 (testing point 27): passengers and eligibility-based class ----
    const eligOf = ids => ids.length ? $.getJSON('{{ route('btc.bus-eligibility') }}', {ids: ids.join(',')}).then(r => { (r || []).forEach(x => busElig[x.employee_id] = x); }) : $.Deferred().resolve();
    function busPassengers() {
        if ($('#btcBookFor').val() === 'self') return [{type: 'employee', id: ME}];
        return $('#btcPassengers .btc-px').map(function () { const t = $(this).find('.btc-pxt').val(); return {type: t, id: Number($(this).find('.btc-pxe').val() || 0), name: $(this).find('.btc-pxg').val()}; }).get();
    }
    function busClass() {
        const px = busPassengers(), emps = px.filter(p => p.type === 'employee' && p.id);
        let max = 'AC';
        emps.forEach(p => { const e = (busElig[p.id] || {}).eligible || 'Non-AC'; if ((BUS_RANK[e] || 0) < (BUS_RANK[max] || 0)) max = e; });
        const cur = $('#btcClass').val();
        $('#btcClass').html('<option value="">— choose —</option>' + Object.keys(BUS_RANK).filter(k => BUS_RANK[k] <= BUS_RANK[max]).map(k => `<option ${k === cur ? 'selected' : ''}>${k}</option>`).join(''));
        $('#btcClassHint').text(emps.length ? 'Eligible up to ' + max + (emps.length > 1 ? ' (lowest of the employees)' : '') + '. If no seat is available, Admin may propose a higher class for your manager to approve.' : '');
        $('#btcPassengers .btc-px').each(function () { const id = Number($(this).find('.btc-pxe').val() || 0), t = $(this).find('.btc-pxt').val(); $(this).find('.btc-pxel').text(t === 'guest' ? 'Guest policy' : (busElig[id] ? busElig[id].eligible : '-')); });
    }
    function pxRow(i) {
        return `<div class="row g-2 align-items-end btc-px mb-1"><div class="col-auto"><span class="btc-label">PAX ${i + 1}</span></div>
            <div class="col-md-2"><select class="form-select form-select-sm btc-pxt" name="passengers[${i}][type]" aria-label="Passenger ${i + 1} type"><option value="employee">Employee</option><option value="guest">Guest</option></select></div>
            <div class="col-md-5 btc-pxew"><select class="form-select form-select-sm btc-pxe" name="passengers[${i}][employee_id]" aria-label="Passenger ${i + 1} employee"></select></div>
            <div class="col-md-5 btc-pxgw" style="display:none"><input class="form-control form-control-sm btc-pxg" name="passengers[${i}][name]" maxlength="100" placeholder="Guest name" aria-label="Passenger ${i + 1} guest name"></div>
            <div class="col-md-3 small btc-pxelw">Eligible: <b class="btc-pxel">-</b></div></div>`;
    }
    $('#btcBookFor').on('change', function () {
        if (this.value === 'self') eligOf([ME]).then(() => { const e = busElig[ME] || {}; $('#btcSelfInfo').text((e.code || '') + ' – ' + (e.name || '') + (CLASS_CATS.includes($('#btcCategory').val()) ? ' · eligible: ' + (e.eligible || '-') : '') + ' · PAX 1'); busClass(); });
        shape();
    });
    $('#btcBusPax').on('change', function () {
        const n = Math.max(0, Math.min(50, Number(this.value) || 0)), $w = $('#btcPassengers'), have = $w.find('.btc-px').length;
        for (let i = have; i < n; i++) {
            $w.append(pxRow(i));
            $w.find('.btc-pxe').last().select2({dropdownParent: $('#btcNewModal'), width: '100%', placeholder: 'Employee code or name', minimumInputLength: 2,
                ajax: {url: '{{ route('btc.approvers') }}', delay: 250, data: p => ({q: p.term}), processResults: d => ({results: d})}});
        }
        $w.find('.btc-px').slice(n).remove();
        busClass();
    });
    $(document).on('change', '#btcPassengers .btc-pxt', function () { const g = this.value === 'guest', $r = $(this).closest('.btc-px'); $r.find('.btc-pxew').toggle(!g); $r.find('.btc-pxgw').toggle(g); if (g) $r.find('.btc-pxe').val(null).trigger('change'); busClass(); });
    $(document).on('change', '#btcPassengers .btc-pxe', function () { const id = Number(this.value || 0); (id && !busElig[id] ? eligOf([id]) : $.Deferred().resolve()).then(busClass); });
    $('#btcPurpose').on('change', function () { const o = String(this.value).startsWith('Other'); $('#btcRemarks').prop('required', o); $('#btcRemarksHint').text(o ? '(required - write the purpose)' : ''); });
    $('#btcAddFile').on('click', () => $('#btcFiles').append(fileRow('supporting')));
    // BTC-REQ-20: employees by code or name
    $('#btcTravellers').select2({dropdownParent: $('#btcNewModal'), width: '100%', placeholder: 'Type employee code or name', ajax: {url: '{{ route('btc.approvers') }}', delay: 250, data: p => ({q: p.term}), processResults: d => ({results: d})}, minimumInputLength: 2});
    // point 109 (15 Dec 2026): Show My Team - tick team members instead of typing each name (up to 10 inline, more in a list)
    let TEAM = null;
    const addTrav = (id, text) => { const $s = $('#btcTravellers'); if (!$s.find('option[value="' + id + '"]').length) $s.append(new Option(text, id, false, false)); };
    const travSel = () => ($('#btcTravellers').val() || []).map(String);
    const teamRow = e => `<label class="d-flex align-items-center gap-2 py-1"><input type="checkbox" class="form-check-input m-0 btc-tm" value="${e.id}" data-text="${esc(e.text)}" ${travSel().includes(String(e.id)) ? 'checked' : ''}>${esc(e.text)}${e.direct ? '' : ' <span class="text-muted">(indirect)</span>'}</label>`;
    function setTeamPick(id, text, on) {
        const cur = travSel().filter(x => x !== String(id));
        if (on) { addTrav(id, text); cur.push(String(id)); }
        $('#btcTravellers').val(cur).trigger('change');
    }
    $('#btcMyTeamBtn').on('click', function () {
        const go = () => {
            if (!TEAM.length) { Swal.fire('No team', 'Nobody reports to you in HR records.', 'info'); return; }
            if (TEAM.length <= 10) { const $i = $('#btcMyTeamInline'); $i.html(TEAM.map(teamRow).join('')).toggle(); return; }
            $('#btcTeamFind').val(''); $('#btcTeamList').html(TEAM.map(teamRow).join('')); $('#btcTeamCount').text(TEAM.length + ' in your team');
            bootstrap.Modal.getOrCreateInstance(document.getElementById('btcTeamModal')).show();
        };
        if (TEAM) return go();
        $(this).prop('disabled', true);
        $.getJSON('{{ route('btc.my-team') }}').done(r => { TEAM = r || []; go(); }).fail(() => Swal.fire('Not loaded', 'Your team could not be loaded. Please try again.', 'error')).always(() => $(this).prop('disabled', false));
    });
    $(document).on('change', '#btcMyTeamInline .btc-tm', function () { setTeamPick(this.value, $(this).data('text'), this.checked); });
    $('#btcTeamFind').on('input', function () { const q = this.value.toLowerCase().trim(); $('#btcTeamList label').each(function () { $(this).toggle(!q || this.textContent.toLowerCase().includes(q)); }); });
    $('#btcTeamAll').on('click', () => $('#btcTeamList label:visible .btc-tm').prop('checked', true));
    $('#btcTeamDone').on('click', function () {
        const keep = travSel().filter(id => !TEAM.some(e => String(e.id) === id));
        $('#btcTeamList .btc-tm:checked').each(function () { addTrav(this.value, $(this).data('text')); keep.push(String(this.value)); });
        $('#btcTravellers').val(keep).trigger('change');
        bootstrap.Modal.getInstance(document.getElementById('btcTeamModal')).hide();
    });
    // point 107 (15 Dec 2026): item-wise estimate for a meeting (or any advance request)
    const estRow = (h = '', a = '') => `<tr><td><input class="form-control form-control-sm btc-esth" list="btcEstHeads" maxlength="60" value="${esc(h)}" aria-label="Expense head"></td><td><input type="number" step="0.01" min="0" max="9999999.99" class="form-control form-control-sm text-end btc-esta" value="${esc(a)}" aria-label="Estimated amount"></td><td><button type="button" class="btn btn-link btn-sm text-danger p-0 btc-estdel" aria-label="Remove item">×</button></td></tr>`;
    function estItems() { try { return JSON.parse($('#btcEstItems').val() || '[]'); } catch (e) { return []; } }
    const estTotal = () => { let t = 0; $('#btcEstRows .btc-esta').each(function () { t += parseFloat(this.value || 0) || 0; }); $('#btcEstTotal').text(fmt(t)); return t; };
    function openEst() {
        const it = estItems();
        $('#btcEstRows').html((it.length ? it : [{h: 'Hotel'}, {h: 'Food'}, {h: 'Board Room'}, {h: 'Projector'}]).map(x => estRow(x.h, x.a ?? '')).join('')); estTotal();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('btcEstModal')).show();
    }
    $('#btcEstBtn').on('click', openEst);
    $('#btcEstAdd').on('click', () => { $('#btcEstRows').append(estRow()); });
    $(document).on('click', '.btc-estdel', function () { $(this).closest('tr').remove(); estTotal(); });
    $(document).on('input', '#btcEstRows input', estTotal);
    $('#btcEstSave').on('click', function () {
        const it = $('#btcEstRows tr').map(function () { const h = $(this).find('.btc-esth').val().trim(), a = parseFloat($(this).find('.btc-esta').val() || 0) || 0; return h && a > 0 ? {h, a: Math.round(a * 100) / 100} : null; }).get();
        $('#btcEstItems').val(it.length ? JSON.stringify(it) : '');
        const t = it.reduce((s, x) => s + x.a, 0);
        $('#btcEstSum').text(it.length ? it.length + ' item(s), total ₹' + fmt(t) : '');
        if (it.length) { $('[name=estimated_amount]').val(t.toFixed(2)); if (!$('[name=quotation_amount]').val()) $('[name=quotation_amount]').val(t.toFixed(2)); }
        bootstrap.Modal.getInstance(document.getElementById('btcEstModal')).hide();
    });
    // 8 Dec 2026 (point 81): persons accounted for = employees named + guests named + you (when included)
    const MY_EMP_ID = '{{ (int) (auth()->user()->employee_id ?? 0) }}';
    function paxTally() {
        const emps = ($('#btcTravellers').val() || []).filter(id => String(id) !== MY_EMP_ID).length;
        const guests = ($('#btcGuests').val() || '').split(',').filter(x => x.trim()).length;
        const self = $('input[name=self_included]:checked').val();
        const named = emps + guests + (self === '1' ? 1 : 0), declared = Number($('#btcPax').val() || 0);
        return {emps, guests, self, named, declared};
    }
    function showPaxTally() {
        const t = paxTally(), ok = t.named === t.declared;
        $('#btcPaxTally').html(`Persons accounted for: <b>${t.named}</b> of ${t.declared} (${t.emps} employee(s), ${t.guests} guest(s)${t.self === '1' ? ', you' : ''}) `
            + (t.self === undefined ? '' : (ok ? '<span class="text-success"><i class="ri-checkbox-circle-line"></i> matches</span>' : '<span class="text-danger"><i class="ri-error-warning-line"></i> does not match the Number of PAX</span>')));
    }
    $(document).on('change', '#btcPax, input[name=self_included]', showPaxTally);
    $('#btcTravellers, #btcGuests').on('change input', showPaxTally);
    $('#btcTravellers, #btcGuests').on('change', function () {
        const n = paxTally().named;
        if (n > Number($('#btcPax').val() || 0)) $('#btcPax').val(n);
    });
    // BTC-AMT-01: amounts up to 99,99,999.99 with two decimals; advance not above the quotation
    const BTC_AMT_MAX = 9999999.99;
    function amtError(el) {
        const v = String(el.value || '').trim();
        if (v === '') return '';
        if (!/^\d+(\.\d{1,2})?$/.test(v)) return 'Enter an amount with up to two decimals.';
        if (parseFloat(v) > BTC_AMT_MAX) return 'Amount cannot be more than ₹99,99,999.99.';
        return '';
    }
    function checkAmounts($form) {
        let ok = true;
        $form.find('input[type=number]').filter((i, el) => /amount|paid|adjusted|tds_on/.test(el.name)).each(function () {
            let msg = amtError(this);
            if (!msg && this.name === 'advance_amount') {
                const q = parseFloat($form.find('[name=quotation_amount]').val() || '0'), adv = parseFloat(this.value || '0');
                if (q > 0 && adv > q) msg = 'Advance needed cannot be more than the quotation amount.';
            }
            $(this).toggleClass('is-invalid', !!msg).next('.invalid-feedback').remove();
            if (msg) { $(this).after('<div class="invalid-feedback">' + msg + '</div>'); ok = false; }
        });
        return ok;
    }
    $(document).on('input', '#btcNewForm input[type=number]', function () {
        $(this).attr({min: 0, max: BTC_AMT_MAX});
        const $f = $(this).closest('form'); const ok = checkAmounts($f);
        $f.find('[data-submit]').prop('disabled', !ok);
    });
    // BTC-NEW-BLANK-01 (20 Nov 2026, tracker tab "20-11-2026" #1): every new case starts from a blank form - nothing is
    // carried over from the case saved before, a draft, or a form closed without saving
    let btcSaving = false, btcToken = '';
    const newToken = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(36).slice(2);
    function freshForm() {
        btcToken = newToken();   // BTC-DUP-01: a new form, a new token
        const f = $('#btcNewForm')[0];
        f.reset();
        $('#btcVendor, #btcTravellers').val(null).trigger('change');
        $('#btcNewForm').find('input:not([type=hidden]):not([type=radio]):not([type=checkbox]), textarea').val('');
        $('#btcPax').val('1');
        $('#btcPassengers').empty(); $('#btcSelfInfo').text('—'); $('#btcBookFor').val('');   // BTC-BUS-01
        $('#btcEstItems').val(''); $('#btcEstSum').text(''); $('#btcMyTeamInline').hide().empty();   // points 107 / 109
        $('#btcNewForm select:not(#btcVendor):not(#btcTravellers)').each(function () { this.selectedIndex = 0; $(this).trigger('change.select2'); });
        const $r = $('.btc-route-radio'); $r.prop('checked', false); $r.first().prop('checked', true);
        $('#btcRoute').val($r.first().val() || $('#btcRoute').attr('value'));
        $('#btcNewForm [data-submit]').prop('disabled', false);
        $('input[name=self_included]').prop('checked', false); $('#btcPaxTally').empty();   // point 81
        shape();
    }
    $('#btcNewModal').on('show.bs.modal', freshForm);
    $('#btcNewForm [data-submit]').on('click', function () {
        if (!checkAmounts($('#btcNewForm'))) return;
        if (!$('#btcPurpose').val()) { Swal.fire('Purpose needed', 'Choose the purpose of the requirement.', 'warning'); return; }
        if (String($('#btcPurpose').val()).startsWith('Other') && !$('#btcRemarks').val().trim()) { Swal.fire('Remarks needed', 'Write the purpose in the remarks.', 'warning'); return; }
        if ($('.btc-bus:visible').length) {   // BTC-BUS-01
            const fr = $('#btcBookFor').val();
            if (!fr) { Swal.fire('Required', 'Choose Booking for: Self or Team + Guest.', 'warning'); return; }
            if (fr === 'team') {
                const n = Number($('#btcBusPax').val() || 0), rows = $('#btcPassengers .btc-px');
                if (!n || rows.length !== n) { Swal.fire('Required', 'Enter the total PAX and each passenger.', 'warning'); return; }
                const bad = rows.filter(function () { return $(this).find('.btc-pxt').val() === 'guest' ? !$(this).find('.btc-pxg').val().trim() : !$(this).find('.btc-pxe').val(); });
                if (bad.length) { Swal.fire('Required', 'Choose the employee or type the guest name for every passenger.', 'warning'); return; }
            }
            if ($('.btc-classw:visible').length && !$('#btcClass').val()) { Swal.fire('Required', 'Choose the travel class.', 'warning'); return; }
            if ($('.btc-veh:visible').length && (!$('#btcPickup').val() || !$('#btcVehType').val())) { Swal.fire('Required', 'Give the pickup time and the vehicle type (Sedan / SUV).', 'warning'); return; }
            $('#btcPax').val(String(fr === 'self' ? 1 : Number($('#btcBusPax').val())));
        }
        if ($('.btc-nobus:visible').length && Number($(this).data('submit'))) {   // 8 Dec 2026 (point 81)
            const t = paxTally();
            if (t.self === undefined) { Swal.fire('Required', 'Are you one of the persons? Choose Yes (included) or No (not included).', 'warning'); return; }
            if (t.named !== t.declared) {
                Swal.fire('Number of PAX does not match', `Number of PAX is ${t.declared}, but ${t.named} accounted for: ${t.emps} employee(s), ${t.guests} guest(s), you: ${t.self === '1' ? 'included' : 'not included'}. Name every person, or correct the Number of PAX.`, 'warning');
                return;
            }
        }
        if ($('.btc-trip:visible').length) {   // BTC-TRIP-01
            const miss = [['#btcFrom', 'Travel from'], ['#btcTo', 'Travel to'], ['#btcGo', 'Travel date (onward)']].concat($('.btc-return:visible').length ? [['#btcRet', 'Return travel date']] : []).filter(([s]) => !String($(s).val() || '').trim()).map(([, l]) => l);
            if (miss.length) { Swal.fire('Required', 'Fill in: ' + miss.join(', ') + '.', 'warning'); return; }
        }
        // BTC-DUP-01 (26 Nov 2026, testing point 25): one request per submission - the buttons are locked while saving and
        // the form carries a one-time token the server accepts once (a double click or a repeated post makes no copy)
        if (btcSaving) return;
        btcSaving = true;
        const $btns = $('#btcNewForm [data-submit]').prop('disabled', true);
        const fd = new FormData($('#btcNewForm')[0]); fd.append('submit', $(this).data('submit')); fd.append('submit_token', btcToken);
        $.ajax({url: '{{ route('btc.store') }}', method: 'POST', data: fd, processData: false, contentType: false, headers: {'X-CSRF-TOKEN': CSRF}})
            .done(r => { Swal.fire('Saved', r.message, r.message.startsWith('Saved as draft') ? 'warning' : 'success'); bootstrap.Modal.getInstance(document.getElementById('btcNewModal')).hide(); freshForm(); load(); })
            .fail(x => Swal.fire('Not saved', (x.responseJSON && (x.responseJSON.message || Object.values(x.responseJSON.errors || {}).flat().join('\n'))) || 'Error', 'error'))
            .always(() => { btcSaving = false; $btns.prop('disabled', false); });
    });

    // BTC-V2: the case window is shared with the Finance screens (admin.btc._casewin)
    const openCase = id => window.BtcCase.open(id);
    $(document).on('btc:changed', load);
    // BTC-REVIEW-01 (point 60): a request waiting for my approval opens in the Review window (My Approvals)
    $('#btcRows').on('click', 'tr[data-id]', function () {
        const id = $(this).data('id'), c = all.find(x => String(x.id) === String(id));
        if (c && c.my_approval && window.BtcReview) { window.BtcReview.open(id); } else { openCase(id); }
    });
    // BTC-REQ-03: the register / queues / inbox open a case here (?case=ID); "New BTC Requirement" opens the form (#new)
    const qs = new URLSearchParams(location.search);
    if (qs.get('case')) openCase(qs.get('case'));
    if (qs.get('tab')) $('#btcTabs .nav-link[data-tab="' + qs.get('tab').replace(/[^a-z_]/g, '') + '"]').trigger('click');   // BTC-CARD-01: dashboard links
    if (location.hash === '#new') bootstrap.Modal.getOrCreateInstance(document.getElementById('btcNewModal')).show();
});
</script>
@endpush
