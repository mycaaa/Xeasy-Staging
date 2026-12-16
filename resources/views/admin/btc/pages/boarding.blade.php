{{-- Point 97 / Sheet13 (16 Dec 2026): Boarding Pass Reconciliation. Boarding passes from Gmail, the upload link, the
     employee, Finance and bulk uploads come into one inbox, are read and matched to the passenger and flight segment of
     an air BTC booking, and wait for Finance. Finance's confirmation (on or after the travel date) verifies the journey;
     when every employee segment of a booking is verified, its Employee JV leaves the hold. The vendor JV and the vendor
     payment never wait for this. --}}
@extends('layouts.app')
@section('content')
@php
    $tone = ['new' => 'secondary', 'exact' => 'success', 'probable' => 'primary', 'multiple' => 'warning', 'unmatched' => 'danger', 'duplicate' => 'dark',
        'review' => 'warning', 'confirmed' => 'success', 'rejected' => 'secondary'];
    $ejvTone = ['held' => 'warning', 'ready' => 'info', 'generated' => 'primary', 'exported' => 'primary', 'posted' => 'success', 'failed' => 'danger'];
    $readName = ['pending' => 'Not read yet', 'read' => 'Read', 'partial' => 'Partly read', 'failed' => 'Could not be read', 'manual' => 'Corrected by hand'];
    $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d-m-Y') : '';
    $tabUrl = fn ($t, $extra = []) => route('btc.bp.index', array_merge(['tab' => $t], $extra));
@endphp
<style>
    .bpx { --bp-navy: #0B2545; --bp-royal: #0052CC; }
    .bpx .bp-tabs { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 2px solid var(--bp-navy); margin-bottom: 10px; }
    .bpx .bp-tabs a { padding: 6px 12px; border-radius: 6px 6px 0 0; color: var(--bp-navy); text-decoration: none; font-size: .85rem; }
    .bpx .bp-tabs a.active { background: var(--bp-navy); color: #fff; }
    .bpx .bp-tabs a:focus-visible { outline: 2px solid var(--bp-royal); outline-offset: 2px; }
    .bpx .bp-card { border: 1px solid #d6dde8; border-left: 4px solid var(--bp-royal); border-radius: 6px; padding: 8px 12px; background: #fff; min-width: 170px; text-decoration: none; color: inherit; display: block; }
    .bpx .bp-card b { display: block; font-size: 1.35rem; color: var(--bp-navy); font-variant-numeric: tabular-nums; }
    .bpx .bp-card span { font-size: .78rem; color: #4a5568; }
    .bpx .bp-card.warn { border-left-color: #d97706; } .bpx .bp-card.bad { border-left-color: #c0392b; } .bpx .bp-card.ok { border-left-color: #1e8449; }
    .bpx table td, .bpx table th { vertical-align: top; }
    .bpx .bp-why { max-width: 330px; white-space: normal; }
    .bpx details summary { cursor: pointer; color: var(--bp-royal); }
</style>
<div class="page-content"><div class="container-fluid xe-screen btc-ui bpx">
    @include('admin.btc.pages._nav', ['title' => 'Boarding Pass Reconciliation', 'icon' => 'ri-flight-takeoff-line',
        'sub' => 'Travel proof for company-booked air tickets: the Employee JV waits until Finance verifies the boarding pass; the vendor JV and payment do not'])
    @if ($flash)<div class="alert alert-info py-2 small">{{ $flash }}</div>@endif
    @foreach (['confirm', 'note', 'release', 'gmail', 'files', 'case_no'] as $ek)
        @if ($errors->has($ek) && $errors->first() !== $errors->first($ek))<div class="alert alert-danger py-2 small">{{ $errors->first($ek) }}</div>@endif
    @endforeach

    <nav class="bp-tabs" aria-label="Boarding pass reconciliation">
        @foreach ($tabs as $k => $l)
            <a href="{{ $tabUrl($k) }}" class="{{ $tab === $k ? 'active' : '' }}" @if ($tab === $k) aria-current="page" @endif>{{ $l }}</a>
        @endforeach
        <a href="{{ route('btc.register', ['category' => 'air']) }}">Air travel BTC cases</a>
        <a href="{{ route('btc.boarding.index') }}">Boarding passes by booking</a>
    </nav>

    @if ($tab === 'dashboard')
        <div class="d-flex flex-wrap gap-2 mb-3">
            <a class="bp-card" href="{{ $tabUrl('ejv') }}"><b>{{ $cards['eligible'] }}</b><span>Air bookings needing a boarding pass</span></a>
            <a class="bp-card warn" href="{{ $tabUrl('pending') }}"><b>{{ $cards['bp_pending'] }}</b><span>Journeys not yet verified</span></a>
            <a class="bp-card" href="{{ route('btc.boarding.index', ['show' => 'received']) }}"><b>{{ $cards['bp_received'] }}</b><span>Bookings with a boarding pass received</span></a>
            <a class="bp-card ok" href="{{ $tabUrl('recon', ['status' => 'exact']) }}"><b>{{ $cards['auto'] }}</b><span>Matched automatically (exact / probable)</span></a>
            <a class="bp-card" href="{{ $tabUrl('recon') }}"><b>{{ $cards['review'] }}</b><span>Waiting for Finance review</span></a>
            <a class="bp-card bad" href="{{ $tabUrl('exceptions') }}"><b>{{ $cards['unmatched'] }}</b><span>Unmatched / multiple / duplicate</span></a>
            <a class="bp-card warn" href="{{ $tabUrl('ejv', ['ejv' => 'held']) }}"><b>{{ $cards['ejv_pending'] }}</b><span>Employee JV not yet generated</span></a>
            <a class="bp-card" href="{{ $tabUrl('ejv', ['ejv' => 'generated']) }}"><b>{{ $cards['ejv_generated'] }}</b><span>Employee JV generated / exported</span></a>
            <a class="bp-card ok" href="{{ $tabUrl('ejv', ['ejv' => 'posted']) }}"><b>{{ $cards['ejv_posted'] }}</b><span>Employee JV posted in Focus</span></a>
        </div>
        <section class="xe-section mb-2 p-3">
            <h2 class="h6 mb-2">Add boarding passes</h2>
            <form method="post" action="{{ route('btc.bp.upload') }}" enctype="multipart/form-data" class="row g-2 align-items-end small">@csrf
                <div class="col-md-4"><label class="form-label mb-1" for="bpFiles">PDF / JPG / PNG files (up to 200)</label>
                    <input id="bpFiles" type="file" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png" class="form-control form-control-sm" required>
                    <label class="mt-1"><input type="checkbox" id="bpFolder"> Choose a whole folder</label></div>
                <div class="col-md-2"><label class="form-label mb-1" for="bpPnr">PNR (optional)</label><input id="bpPnr" name="pnr" maxlength="20" class="form-control form-control-sm"></div>
                <div class="col-md-2"><label class="form-label mb-1" for="bpName">Passenger (optional)</label><input id="bpName" name="name" maxlength="120" class="form-control form-control-sm"></div>
                <div class="col-md-2"><label class="form-label mb-1" for="bpDate">Travel date (optional)</label><input id="bpDate" type="date" name="date" class="form-control form-control-sm"></div>
                <div class="col-md-2"><label class="form-label mb-1" for="bpCase">BTC ID (optional)</label><input id="bpCase" name="case_no" maxlength="30" class="form-control form-control-sm" placeholder="BTC/26/00012"></div>
                <div class="col-12"><button class="xe-btn xe-btn-blue"><i class="ri-upload-2-line"></i> Add to the inbox</button>
                    <span class="text-muted ms-2">Each file is read for passenger, PNR, ticket, flight, date and sector and matched to the booking. The same file is never added twice.</span></div>
            </form>
        </section>
        <section class="xe-section mb-2 p-3 small">
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <span><b>Gmail</b> ({{ config('btc.gmail.mailbox') }}):
                    @if (! $gmailReady) not set up on the server yet
                    @elseif (! $gmailOn) not connected
                    @else connected{{ $gmail->email ? ' as '.$gmail->email : '' }}, last read {{ $gmail->last_sync_at ? \Carbon\Carbon::parse($gmail->last_sync_at)->format('d-m-Y H:i') : 'never' }}@endif</span>
                @if ($gmailOn)
                    <form method="post" action="{{ route('btc.bp.gmail.sync') }}" class="d-inline">@csrf<button class="xe-btn xe-btn-plain"><i class="ri-mail-download-line"></i> Sync Emails</button></form>
                @endif
                @if ($unread)
                    <form method="post" action="{{ route('btc.bp.read') }}" class="d-inline">@csrf<button class="xe-btn xe-btn-plain"><i class="ri-scan-2-line"></i> Read unread files ({{ $unread }})</button></form>
                @endif
                <a class="xe-btn xe-btn-plain" href="{{ route('btc.bp.export', 'pending') }}"><i class="ri-file-excel-2-line"></i> Pending boarding passes</a>
                <a class="xe-btn xe-btn-plain" href="{{ route('btc.bp.export', 'recon') }}"><i class="ri-file-excel-2-line"></i> Reconciliation findings</a>
                <a class="xe-btn xe-btn-plain" href="{{ route('btc.bp.export', 'ejv') }}"><i class="ri-file-excel-2-line"></i> Employee JV pending</a>
            </div>
            @if ($gmail && $gmail->last_sync_note)<div class="text-muted mt-1">{{ $gmail->last_sync_note }}</div>@endif
        </section>
    @endif

    @if (in_array($tab, ['inbox', 'recon', 'exceptions'], true))
        <form method="get" class="d-flex flex-wrap gap-2 align-items-end small mb-2">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <div><label class="form-label mb-1" for="fq">Search</label><input id="fq" name="q" value="{{ $q }}" class="form-control form-control-sm" placeholder="PNR, passenger, file, email, flight"></div>
            <div><label class="form-label mb-1" for="fs">Match</label><select id="fs" name="status" class="form-select form-select-sm"><option value="">All</option>
                @foreach ($match as $k => $l)<option value="{{ $k }}" @selected(request('status') === $k)>{{ $l }}</option>@endforeach</select></div>
            <div><label class="form-label mb-1" for="fsrc">Source</label><select id="fsrc" name="source" class="form-select form-select-sm"><option value="">All</option>
                @foreach ($sources as $k => $l)<option value="{{ $k }}" @selected(request('source') === $k)>{{ $l }}</option>@endforeach</select></div>
            <div><label class="form-label mb-1" for="ff">Travel from</label><input id="ff" type="date" name="from" value="{{ request('from') }}" class="form-control form-control-sm"></div>
            <div><label class="form-label mb-1" for="ft">to</label><input id="ft" type="date" name="to" value="{{ request('to') }}" class="form-control form-control-sm"></div>
            <button class="xe-btn xe-btn-plain">Filter</button>
            @if ($unread)
                <button class="xe-btn xe-btn-plain" formmethod="post" formaction="{{ route('btc.bp.read') }}" name="_token" value="{{ csrf_token() }}"><i class="ri-scan-2-line"></i> Read unread files ({{ $unread }})</button>
            @endif
            <a class="xe-btn xe-btn-plain ms-auto" href="{{ route('btc.bp.export', 'recon') }}"><i class="ri-file-excel-2-line"></i> Excel</a>
        </form>
        @if ($tab === 'recon')<div class="small text-muted mb-2">Matched boarding passes waiting for Finance. Tick the ones you have checked against the boarding pass and press Confirm. A boarding pass is not accepted before its travel date.</div>@endif
        @if ($tab === 'exceptions')<div class="small text-muted mb-2">No booking found, several passengers fit, the same boarding pass came twice, or it was rejected. Correct what was read, or choose the booking passenger, then confirm.</div>@endif
        <form method="post" action="{{ route('btc.bp.confirm') }}" id="bpMain">@csrf
            <div class="table-responsive"><table class="table table-sm table-bordered small bg-white">
                <thead class="table-light"><tr>
                    @if ($finance)<th style="width:2rem"><input type="checkbox" id="bpAll" aria-label="Tick all"></th>@endif
                    <th>#</th><th>Received</th><th>Boarding pass</th><th>Passenger · PNR</th><th>Flight · date · sector</th><th>Match</th><th>BTC booking passenger</th>
                </tr></thead>
                <tbody>
                @forelse ($list as $r)
                    @php $cands = (array) json_decode((string) $r->candidates, true); $locked = in_array($r->match_status, ['confirmed'], true); @endphp
                    <tr>
                        @if ($finance)<td>@unless ($locked)<input type="checkbox" name="ids[]" value="{{ $r->id }}" class="bpTick" aria-label="Tick #{{ $r->id }}">@endunless</td>@endif
                        <td>{{ $r->id }}@if ($r->pass_no > 1)<div class="text-muted">pass {{ $r->pass_no }}</div>@endif</td>
                        <td>{{ $sources[$r->source] ?? $r->source }}<div class="text-muted">{{ \Carbon\Carbon::parse($r->email_received_at ?: $r->created_at)->format('d-m-Y H:i') }}</div>
                            @if ($r->sender)<div class="text-muted text-truncate" style="max-width:180px" title="{{ $r->sender }}">{{ $r->sender }}</div>@endif
                            @if ($r->email_subject)<div class="text-truncate" style="max-width:180px" title="{{ $r->email_subject }}">{{ $r->email_subject }}</div>@endif</td>
                        <td><a href="{{ route('btc.bp.file', $r->id) }}" target="_blank" rel="noopener"><i class="ri-file-text-line"></i> {{ \Illuminate\Support\Str::limit($r->file_name, 34) }}</a>
                            <div class="text-muted">{{ $readName[$r->extract_status] ?? $r->extract_status }}</div>
                            @if ($r->extract_note)<div class="text-muted bp-why">{{ $r->extract_note }}</div>@endif</td>
                        <td>{{ $r->passenger_name ?: '-' }}<div><b>{{ $r->pnr }}</b>@if ($r->ticket_no) · {{ $r->ticket_no }}@endif</div>
                            @if ($r->hint_pnr || $r->hint_name || $r->hint_date)<div class="text-muted">given with upload: {{ trim($r->hint_pnr.' '.$r->hint_name.' '.$d($r->hint_date)) }}</div>@endif</td>
                        <td>{{ $r->flight_no }}@if ($r->airline && ! str_starts_with((string) $r->flight_no, (string) $r->airline)) <span class="text-muted">{{ $r->airline }}</span>@endif
                            <div>{{ $d($r->travel_date) }}</div><div>{{ trim($r->from_airport.' - '.$r->to_airport, ' -') }}</div></td>
                        <td><span class="badge bg-{{ $tone[$r->match_status] ?? 'secondary' }}">{{ $match[$r->match_status] ?? $r->match_status }}</span>
                            <div class="bp-why">{{ $r->match_reason }}</div>
                            @if ($r->confirmed_at)<div class="text-muted">{{ \Carbon\Carbon::parse($r->confirmed_at)->format('d-m-Y H:i') }} {{ $r->confirmed_by }}</div>@endif</td>
                        <td>
                            @if ($r->btc_case_id)<a href="#" onclick="window.BtcCase && BtcCase.open({{ (int) $r->btc_case_id }}); return false;">{{ $caseNos[$r->btc_case_id] ?? '#'.$r->btc_case_id }}</a>@endif
                            @if ($finance && ! $locked && $cands)
                                <label class="visually-hidden" for="pick{{ $r->id }}">Booking passenger for #{{ $r->id }}</label>
                                <select id="pick{{ $r->id }}" name="pick[{{ $r->id }}]" class="form-select form-select-sm mt-1" style="max-width:300px">
                                    <option value="">{{ $r->segment_key ? 'As matched' : 'Choose the passenger' }}</option>
                                    @foreach ($cands as $cnd)
                                        <option value="{{ $cnd['case_id'] }}|{{ $cnd['key'] }}" @disabled(! empty($cnd['taken']))>{{ $cnd['case_no'] }} · {{ $cnd['name'] ?: $cnd['code'] }} ({{ $cnd['code'] }}) · {{ $cnd['leg'] }} {{ $d($cnd['date'] ?? null) }}{{ ! empty($cnd['taken']) ? ' - already verified' : '' }}</option>
                                    @endforeach
                                </select>
                            @elseif ($r->emp_code)<div class="text-muted">{{ $r->emp_code }}</div>@endif
                            @if ($finance && ! $locked)
                                <details class="mt-1"><summary>Correct the details</summary>
                                    <div class="d-grid gap-1 mt-1" style="max-width:300px">
                                        <input form="bpc{{ $r->id }}" name="passenger_name" value="{{ $r->passenger_name }}" placeholder="Passenger name" aria-label="Passenger name" class="form-control form-control-sm">
                                        <input form="bpc{{ $r->id }}" name="pnr" value="{{ $r->pnr ?: $r->hint_pnr }}" placeholder="PNR" aria-label="PNR" class="form-control form-control-sm">
                                        <input form="bpc{{ $r->id }}" name="ticket_no" value="{{ $r->ticket_no }}" placeholder="Ticket number" aria-label="Ticket number" class="form-control form-control-sm">
                                        <input form="bpc{{ $r->id }}" name="flight_no" value="{{ $r->flight_no }}" placeholder="Flight (6E 234)" aria-label="Flight number" class="form-control form-control-sm">
                                        <input form="bpc{{ $r->id }}" type="date" name="travel_date" value="{{ $r->travel_date ?: $r->hint_date }}" aria-label="Travel date" class="form-control form-control-sm">
                                        <div class="d-flex gap-1"><input form="bpc{{ $r->id }}" name="from_airport" value="{{ $r->from_airport }}" placeholder="From" aria-label="From" class="form-control form-control-sm">
                                            <input form="bpc{{ $r->id }}" name="to_airport" value="{{ $r->to_airport }}" placeholder="To" aria-label="To" class="form-control form-control-sm"></div>
                                        <button form="bpc{{ $r->id }}" class="xe-btn xe-btn-plain">Save and match again</button>
                                        <button form="bpc{{ $r->id }}" formaction="{{ route('btc.bp.reread', $r->id) }}" class="xe-btn xe-btn-plain">Read the file again</button>
                                    </div>
                                </details>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-muted">Nothing here.@if ($tab === 'inbox') Add boarding passes on the Dashboard, through an upload link or from Gmail.@endif</td></tr>
                @endforelse
                </tbody>
            </table></div>
            @if ($finance && $list->count())
                <div class="d-flex flex-wrap gap-2 align-items-end small">
                    <div class="flex-grow-1" style="max-width:380px"><label class="form-label mb-1" for="bpRemark">Remark (optional; with Reject, the reason)</label><input id="bpRemark" name="remark" maxlength="300" class="form-control form-control-sm"></div>
                    <button class="xe-btn xe-btn-blue" name="go" value="confirm"><i class="ri-checkbox-circle-line"></i> Confirm &amp; Generate Employee JV</button>
                    <button class="xe-btn xe-btn-plain" formaction="{{ route('btc.bp.reject') }}" id="bpReject"><i class="ri-close-circle-line"></i> Reject</button>
                    <span class="text-muted">Confirm verifies the ticked passengers' journeys. When every employee of a booking is verified, its Employee JV is released and numbered (if the vendor JV is already numbered).</span>
                </div>
            @endif
        </form>
        @foreach ($list as $r)<form method="post" action="{{ route('btc.bp.correct', $r->id) }}" id="bpc{{ $r->id }}">@csrf</form>@endforeach
        <div class="mt-2">{{ $list->links() }}</div>
    @endif

    @if (in_array($tab, ['pending', 'ejv'], true))
        <form method="get" class="d-flex flex-wrap gap-2 align-items-end small mb-2">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <div><label class="form-label mb-1" for="pq">Search</label><input id="pq" name="q" value="{{ $q }}" class="form-control form-control-sm" placeholder="BTC ID, PNR, employee, vendor, sector"></div>
            @if ($tab === 'ejv')
                <div><label class="form-label mb-1" for="pe">Employee JV</label><select id="pe" name="ejv" class="form-select form-select-sm"><option value="">All</option>
                    @foreach ($ejvNames as $k => $l)<option value="{{ $k }}" @selected(request('ejv') === $k)>{{ $l }}</option>@endforeach
                    <option value="none" @selected(request('ejv') === 'none')>Not yet in the Employee JV flow</option></select></div>
            @else
                <div><label class="form-label mb-1" for="pa">Travelled</label><select id="pa" name="age" class="form-select form-select-sm"><option value="">Any time</option>
                    @foreach ([7 => 'over 7 days ago', 15 => 'over 15 days ago', 30 => 'over 30 days ago'] as $k => $l)<option value="{{ $k }}" @selected((string) request('age') === (string) $k)>{{ $l }}</option>@endforeach</select></div>
            @endif
            <div><label class="form-label mb-1" for="pf">Travel from</label><input id="pf" type="date" name="from" value="{{ request('from') }}" class="form-control form-control-sm"></div>
            <div><label class="form-label mb-1" for="pt">to</label><input id="pt" type="date" name="to" value="{{ request('to') }}" class="form-control form-control-sm"></div>
            <button class="xe-btn xe-btn-plain">Filter</button>
            <a class="xe-btn xe-btn-plain ms-auto" href="{{ route('btc.bp.export', $tab === 'ejv' ? 'ejv' : 'pending') }}"><i class="ri-file-excel-2-line"></i> Excel</a>
        </form>
        <form method="post" action="{{ route('btc.bp.ejv') }}">@csrf
            <div class="table-responsive"><table class="table table-sm table-bordered small bg-white">
                <thead class="table-light"><tr>
                    @if ($finance && $tab === 'ejv')<th style="width:2rem"><input type="checkbox" id="bpAll" aria-label="Tick all"></th>@endif
                    <th>BTC ID</th><th>Employee · vendor</th><th>PNR · travel</th><th>Journeys verified</th><th>Vendor JV</th><th>Employee JV</th>@if ($finance && $tab === 'pending')<th>Release without boarding pass</th>@endif
                </tr></thead>
                <tbody>
                @forelse ($bookings as $c)
                    @php
                        $p = $prog[$c->id];
                        $held = \App\Services\Btc\BtcFocusExport::ejvHeld($c);
                        $es = $c->ejv_status ?: ($held ? 'held' : null);
                        $doneKeys = \Illuminate\Support\Facades\DB::table('btc_bp_passes')->where('btc_case_id', $c->id)->where('match_status', 'confirmed')->pluck('segment_key')->flip();
                    @endphp
                    <tr>
                        @if ($finance && $tab === 'ejv')<td>@if ($c->focus_ejv_doc)<input type="checkbox" name="ids[]" value="{{ $c->id }}" class="bpTick" aria-label="Tick {{ $c->case_no }}">@endif</td>@endif
                        <td><a href="#" onclick="window.BtcCase && BtcCase.open({{ $c->id }}); return false;">{{ $c->case_no }}</a></td>
                        <td>{{ trim($c->emp_code.' '.$c->emp_name) }}<div class="text-muted">{{ $c->vendor_name }}</div></td>
                        <td><b>{{ $c->pnr }}</b><div>{{ optional($c->travel_date)->format('d-m-Y') }} {{ $c->travel_sector }}</div>
                            @if ($c->travel_date && $c->travel_date->isPast())<div class="text-muted">{{ (int) $c->travel_date->diffInDays(today()) }} days ago</div>@endif</td>
                        <td>{{ $p['done'] }} of {{ $p['need'] }}
                            @foreach ($p['segs'] as $s)<div class="{{ isset($doneKeys[$s['key']]) ? 'text-success' : 'text-muted' }}">{{ isset($doneKeys[$s['key']]) ? '✓' : '○' }} {{ $s['name'] ?: $s['code'] }} · {{ $s['leg'] }}</div>@endforeach
                            @if ($c->bp_verified_at)<div class="text-success">Verified {{ \Carbon\Carbon::parse($c->bp_verified_at)->format('d-m-Y') }} {{ $c->bp_verified_by }}</div>@endif</td>
                        <td>{{ $c->focus_jv_doc ?: 'Not yet' }}@if ($c->focus_status)<div class="text-muted">{{ \App\Services\Btc\BtcFocusExport::STATUSES[$c->focus_status] ?? $c->focus_status }}</div>@endif</td>
                        <td>@if ($es)<span class="badge bg-{{ $ejvTone[$es] ?? 'secondary' }}">{{ $ejvNames[$es] ?? $es }}</span>@else <span class="text-muted">-</span>@endif
                            @if ($c->focus_ejv_doc)<div>{{ $c->focus_ejv_doc }}</div>@endif
                            @if ($c->ejv_status_note)<div class="text-muted bp-why">{{ $c->ejv_status_note }}</div>@endif</td>
                        @if ($finance && $tab === 'pending')
                            <td>@unless ($c->bp_verified_at)
                                <details><summary>Release</summary>
                                    <input form="bpr{{ $c->id }}" name="reason" minlength="5" maxlength="300" required placeholder="Why (other travel proof ...)" aria-label="Reason to release {{ $c->case_no }}" class="form-control form-control-sm mt-1">
                                    <button form="bpr{{ $c->id }}" class="xe-btn xe-btn-plain mt-1">Release Employee JV</button>
                                </details>
                            @endunless</td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-muted">Nothing here.</td></tr>
                @endforelse
                </tbody>
            </table></div>
            @if ($finance && $tab === 'ejv' && $bookings->count())
                <div class="d-flex flex-wrap gap-2 align-items-end small">
                    <div><label class="form-label mb-1" for="ejvS">Mark the ticked Employee JVs</label><select id="ejvS" name="status" class="form-select form-select-sm"><option value="posted">Posted in Focus</option><option value="failed">Failed in Focus (give the reason)</option></select></div>
                    <div class="flex-grow-1" style="max-width:380px"><label class="form-label mb-1" for="ejvN">Reason / Focus reference</label><input id="ejvN" name="note" maxlength="300" class="form-control form-control-sm"></div>
                    <button class="xe-btn xe-btn-blue">Save</button>
                </div>
            @endif
        </form>
        @if ($finance && $tab === 'pending')
            @foreach ($bookings as $c)<form method="post" action="{{ route('btc.bp.release', $c->id) }}" id="bpr{{ $c->id }}">@csrf</form>@endforeach
        @endif
        <div class="mt-2">{{ $bookings->links() }}</div>
    @endif

    @if ($tab === 'links')
        <div class="row g-2">
            <div class="col-lg-6"><section class="xe-section p-3 h-100 small">
                <h2 class="h6">Upload links for travel vendors / employees</h2>
                <p class="text-muted mb-2">A link opens a simple page (no login) where boarding passes can be sent with the PNR, passenger name and travel date. It only adds files to the inbox and shows nothing back. Give each vendor its own link; switch a link off when it is no longer needed.</p>
                @if ($newLink)
                    <div class="alert alert-success py-2"><div class="fw-semibold">New link - copy it now, it is shown only once:</div>
                        <div class="input-group input-group-sm mt-1"><input id="bpNewLink" class="form-control" value="{{ $newLink }}" readonly aria-label="New upload link"><button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('bpNewLink').value)">Copy</button></div></div>
                @endif
                @if ($finance)
                    <form method="post" action="{{ route('btc.bp.link.create') }}" class="d-flex flex-wrap gap-2 align-items-end mb-2">@csrf
                        <div><label class="form-label mb-1" for="lkL">For</label><input id="lkL" name="label" required maxlength="120" class="form-control form-control-sm" placeholder="Travel agency name"></div>
                        <div><label class="form-label mb-1" for="lkD">Valid for (days)</label><input id="lkD" type="number" name="days" min="1" max="365" value="90" class="form-control form-control-sm" style="width:90px"></div>
                        <button class="xe-btn xe-btn-blue">Make link</button>
                    </form>
                @endif
                <table class="table table-sm table-bordered mb-0"><thead class="table-light"><tr><th>For</th><th>Valid till</th><th>Files</th><th>By</th><th></th></tr></thead><tbody>
                    @forelse ($links as $l)
                        @php $live = $l->active && (! $l->expires_at || \Carbon\Carbon::parse($l->expires_at)->isFuture()); @endphp
                        <tr><td>{{ $l->label }}</td><td>{{ $d($l->expires_at) }}@unless ($live) <span class="badge bg-secondary">off</span>@endunless</td><td>{{ (int) $l->uploads }}</td><td>{{ $l->created_by }}</td>
                            <td>@if ($finance && $l->active)<form method="post" action="{{ route('btc.bp.link.off', $l->id) }}">@csrf<button class="btn btn-link btn-sm p-0">Switch off</button></form>@endif</td></tr>
                    @empty
                        <tr><td colspan="5" class="text-muted">No links yet.</td></tr>
                    @endforelse
                </tbody></table>
            </section></div>
            <div class="col-lg-6"><section class="xe-section p-3 h-100 small">
                <h2 class="h6">Gmail: {{ config('btc.gmail.mailbox') }}</h2>
                <p class="text-muted mb-2">Boarding passes mailed to this box are read into the inbox when the workspace opens (at most every {{ (int) config('btc.gmail.auto_sync_minutes', 15) }} minutes) and with Sync Emails. Access is Google's own read-only sign-in: no password is kept in Xeasy, only an encrypted access token. Each email is imported once.</p>
                @if (! $gmailReady)
                    <div class="alert alert-warning py-2 mb-2">Not set up on the server yet. The server needs a Google Cloud OAuth client (Web application, Gmail API on) in .env as GOOGLE_BP_CLIENT_ID and GOOGLE_BP_CLIENT_SECRET, with this redirect address: <code>{{ route('btc.bp.gmail.callback') }}</code></div>
                @elseif (! $gmailOn)
                    @if ($finance)
                        <form method="get" action="{{ route('btc.bp.gmail.connect') }}" class="d-flex flex-wrap gap-2 align-items-end">
                            <div><label class="form-label mb-1" for="gmF">Import mail from</label><input id="gmF" type="date" name="from" value="{{ now()->subDays(30)->toDateString() }}" class="form-control form-control-sm"></div>
                            <button class="xe-btn xe-btn-blue"><i class="ri-google-line"></i> Connect Gmail</button>
                        </form>
                        <div class="text-muted mt-1">Google opens; the mailbox owner signs in there and allows read-only access.</div>
                    @else <div>Not connected. Finance connects it.</div>@endif
                @else
                    <div>Connected{{ $gmail->email ? ' as '.$gmail->email : '' }} by {{ $gmail->connected_by }}; importing mail from {{ $d($gmail->import_from) }}. Last read: {{ $gmail->last_sync_at ? \Carbon\Carbon::parse($gmail->last_sync_at)->format('d-m-Y H:i') : 'never' }}.</div>
                    @if ($gmail->last_sync_note)<div class="text-muted">{{ $gmail->last_sync_note }}</div>@endif
                    <div class="d-flex gap-2 mt-2">
                        <form method="post" action="{{ route('btc.bp.gmail.sync') }}">@csrf<button class="xe-btn xe-btn-blue"><i class="ri-mail-download-line"></i> Sync Emails</button></form>
                        @if ($finance)<form method="post" action="{{ route('btc.bp.gmail.disconnect') }}">@csrf<button class="xe-btn xe-btn-plain">Disconnect</button></form>@endif
                    </div>
                @endif
                @if ($emails->count())
                    <h3 class="h6 mt-3">Recent emails</h3>
                    <table class="table table-sm table-bordered mb-0"><thead class="table-light"><tr><th>Received</th><th>From · subject</th><th>Files</th><th>Result</th></tr></thead><tbody>
                        @foreach ($emails as $e)
                            <tr><td>{{ $e->received_at ? \Carbon\Carbon::parse($e->received_at)->format('d-m-Y H:i') : '' }}</td><td>{{ $e->sender }}<div class="text-muted">{{ $e->subject }}</div></td><td>{{ (int) $e->attachments }}</td>
                                <td>{{ ['done' => 'Imported', 'skipped' => 'No boarding pass file', 'failed' => 'Failed - tried again next sync'][$e->status] ?? $e->status }}@if ($e->note)<div class="text-muted">{{ $e->note }}</div>@endif</td></tr>
                        @endforeach
                    </tbody></table>
                @endif
            </section></div>
        </div>
    @endif
</div></div>
@include('admin.btc._casewin')
<script>
    (function () {
        const all = document.getElementById('bpAll');
        if (all) all.addEventListener('change', () => document.querySelectorAll('.bpTick').forEach(t => { t.checked = all.checked; }));
        const rej = document.getElementById('bpReject');
        if (rej) rej.addEventListener('click', e => {
            const r = document.getElementById('bpRemark');
            if (r && !r.value.trim()) { e.preventDefault(); r.focus(); r.setCustomValidity('Give the reason for rejecting'); r.reportValidity(); setTimeout(() => r.setCustomValidity(''), 2000); return; }
            const f = rej.form; let h = f.querySelector('input[name="reason"]');
            if (!h) { h = document.createElement('input'); h.type = 'hidden'; h.name = 'reason'; f.appendChild(h); }
            h.value = r ? r.value : '';
        });
        const folder = document.getElementById('bpFolder'), files = document.getElementById('bpFiles');
        if (folder && files) folder.addEventListener('change', () => { if (folder.checked) files.setAttribute('webkitdirectory', ''); else files.removeAttribute('webkitdirectory'); });
    })();
</script>
@endsection
