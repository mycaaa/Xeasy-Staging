{{-- ODO-LATE-01 (2 Dec 2026, testing point 63): Late Odometer - Pending Manual Punching --}}
@extends('layouts.app')
@section('content')
<style>
    .lo { --lo-blue:#1261D8; --lo-navy:#173B70; --lo-lblue:#EAF2FF; --lo-orange:#FFF0DF; --lo-green:#E8F7EF; --lo-grey:#F3F5F9; --lo-line:#dfe4ee; }
    .lo h4 { color:var(--lo-navy); font-weight:700; margin:0; }
    .lo .lo-sub { color:#5b6b85; font-size:13px; }
    .lo .lo-filter { background:#fff; border:1px solid var(--lo-line); border-radius:10px; padding:12px 14px; }
    .lo .lo-filter label { font-size:12px; color:#5b6b85; margin-bottom:2px; display:block; }
    .lo .btn-lo { background:var(--lo-blue); color:#fff; border:1px solid var(--lo-blue); }
    .lo .btn-lo:hover, .lo .btn-lo:focus { background:#0e51b6; color:#fff; }
    .lo .btn-lo-out { background:#fff; color:var(--lo-blue); border:1px solid var(--lo-blue); }
    .lo .btn-lo-out:hover { background:var(--lo-lblue); color:var(--lo-blue); }
    .lo .lo-card { border-radius:10px; padding:14px 16px; display:flex; align-items:center; gap:14px; border:1px solid transparent; height:100%; }
    .lo .lo-card .ic { width:42px; height:42px; border-radius:50%; background:#fff; display:flex; align-items:center; justify-content:center; font-size:21px; flex:0 0 42px; }
    .lo .lo-card .n { font-size:24px; font-weight:700; color:var(--lo-navy); line-height:1.1; font-variant-numeric:tabular-nums; }
    .lo .lo-card .t { font-size:13px; color:#33435f; }
    .lo .c1 { background:var(--lo-lblue); border-color:#cfe0fb; } .lo .c1 .ic { color:var(--lo-blue); }
    .lo .c2 { background:var(--lo-orange); border-color:#f6dcbc; } .lo .c2 .ic { color:#d97706; }
    .lo .c3 { background:var(--lo-green); border-color:#c9ebd8; } .lo .c3 .ic { color:#15803d; }
    .lo .lo-table { background:#fff; border:1px solid var(--lo-line); border-radius:10px; overflow:hidden; }
    .lo table { margin:0; font-size:13px; }
    .lo thead th { background:var(--lo-lblue); color:var(--lo-navy); font-weight:600; white-space:nowrap; border-bottom:1px solid #cfe0fb; vertical-align:middle; }
    .lo td { border-color:var(--lo-grey); vertical-align:middle; }
    .lo .num { text-align:right; font-variant-numeric:tabular-nums; }
    .lo .b0 { color:#a0aec0; }
    .lo .late4 { color:#b42318; font-weight:700; }
    .lo .tot { font-weight:700; color:var(--lo-navy); }
    .lo .det { background:#fbfcfe; }
    .lo .det table { background:#fff; border:1px solid var(--lo-line); }
    .lo .det thead th { background:var(--lo-grey); color:#33435f; }
    .lo .st { display:inline-block; padding:2px 8px; border-radius:10px; font-size:12px; white-space:nowrap; }
    .lo .st-pend { background:var(--lo-orange); color:#9a4b00; }
    .lo .st-done { background:var(--lo-green); color:#166534; }
    .lo .st-muted { background:var(--lo-grey); color:#5b6b85; }
    .lo .st-wait { background:#fde8e8; color:#9b1c1c; }   /* point 99: late upload pending approval */
    .lo .rule { font-size:12px; color:#5b6b85; }
</style>
<div class="page-content lo"><div class="container-fluid">
    <div class="mb-3">
        <h4>Late Odometer – Pending Manual Punching</h4>
        <div class="lo-sub">Review, analyse and manually punch late odometer uploads based on department-wise upload timelines.
            @if (\Illuminate\Support\Facades\Route::has('odo.policy') && auth()->user() && (auth()->user()->can('odo_policy_view') || auth()->user()->can('odo_policy_edit') || auth()->user()->can('general_settings')))
                <a href="{{ route('odo.policy') }}" class="ms-1">Department timelines and approvals</a>
            @endif
        </div>
        <div class="rule mt-1">Supply Chain: same-day upload. Other departments: same day or next day. Uploads in time with no odometer issue are punched by the system. Later uploads are not punched automatically; they wait here (not on Verify Running Km) from {{ $settings && $settings->effective_date ? \Carbon\Carbon::parse($settings->effective_date)->format('d-m-Y') : '-' }}. Days late = upload date − odometer date.</div>
    </div>

    <form method="get" action="{{ route('verifier.late.odometer') }}" class="lo-filter mb-3" id="loFilter">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label for="loDept">Department</label>
                <select name="dept" id="loDept" class="form-select form-select-sm">
                    <option value="all" @selected($dept === 'all')>All Departments</option>
                    <option value="scm" @selected($dept === 'scm')>Supply Chain</option>
                    <option value="other" @selected($dept === 'other')>Other Departments</option>
                    @if ($departments)
                        <optgroup label="Department">
                            @foreach ($departments as $id => $name)
                                <option value="d{{ $id }}" @selected($dept === 'd'.$id)>{{ $name }}</option>
                            @endforeach
                        </optgroup>
                    @endif
                </select>
            </div>
            <div class="col-md-4">
                <label for="loEmp">Employee</label>
                <select name="emp" id="loEmp" class="form-select form-select-sm">
                    <option value="0">All Employees</option>
                    @foreach ($employees as $e)
                        <option value="{{ $e['id'] }}" @selected($emp === $e['id'])>{{ $e['label'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label for="loMonth">Month</label>
                <select name="month" id="loMonth" class="form-select form-select-sm">
                    @foreach ($months as $m => $label)
                        <option value="{{ $m }}" @selected($month === $m)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-lo px-3"><i class="ri-search-line"></i> Search</button>
                <a href="{{ route('verifier.late.odometer') }}" class="btn btn-sm btn-lo-out px-3"><i class="ri-refresh-line"></i> Reset</a>
            </div>
        </div>
    </form>

    <div class="row g-3 mb-3">
        <div class="col-md-4"><div class="lo-card c1"><div class="ic"><i class="ri-group-line"></i></div><div><div class="n">{{ number_format($cards['employees']) }}</div><div class="t">Total Employees <span class="text-muted">(with odometer entries in {{ $months[$month] }})</span></div></div></div></div>
        <div class="col-md-4"><div class="lo-card c2"><div class="ic"><i class="ri-alert-line"></i></div><div><div class="n">{{ number_format($cards['late_employees']) }}</div><div class="t">Employees with Late Uploads</div></div></div></div>
        <div class="col-md-4"><div class="lo-card c3"><div class="ic"><i class="ri-time-line"></i></div><div><div class="n">{{ number_format($cards['late_uploads']) }}</div><div class="t">Total Late Uploads <span class="text-muted">({{ number_format($cards['pending']) }} pending manual punch{{ ! empty($cards['waiting']) ? ', '.number_format($cards['waiting']).' pending approval' : '' }})</span></div></div></div></div>
    </div>

    <div class="d-flex align-items-center gap-2 mb-2">
        <button type="button" class="btn btn-sm btn-lo" id="loBulk" disabled><i class="ri-checkbox-multiple-line"></i> Bulk Punch All (<span id="loSel">0</span>)</button>
        <span class="small text-muted">Select employees with pending entries to punch them together.</span>
    </div>

    <div class="lo-table"><div class="table-responsive">
        <table class="table table-sm align-middle" id="loTable">
            <thead><tr>
                <th style="width:32px"><input type="checkbox" class="form-check-input" id="loAll" aria-label="Select all employees with pending entries"></th>
                <th>Employee Code</th><th>Employee Name</th><th>Department</th><th>Month</th>
                <th class="num">Total Late Uploads</th><th class="num">1 Day Late</th><th class="num">2 Days Late</th><th class="num">3 Days Late</th><th class="num">4+ Days Late</th>
                <th>Late Upload Details</th><th>Action</th>
            </tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr data-emp="{{ $r['emp'] }}">
                    <td>@if ($r['pending'])<input type="checkbox" class="form-check-input lo-pick" value="{{ $r['emp'] }}" aria-label="Select {{ $r['name'] }}">@endif</td>
                    <td>{{ $r['code'] }}</td>
                    <td class="fw-semibold">{{ $r['name'] }}</td>
                    <td>{{ $r['dept'] }}</td>
                    <td class="text-nowrap">{{ $months[$month] }}</td>
                    <td class="num tot">{{ $r['total'] }}</td>
                    @foreach (['1', '2', '3', '4'] as $k)
                        <td class="num {{ $r['b'][$k] ? ($k === '4' ? 'late4' : '') : 'b0' }}">{{ $r['b'][$k] }}</td>
                    @endforeach
                    <td><a href="javascript:void(0)" class="lo-toggle" data-target="#lo-d-{{ $r['emp'] }}" aria-expanded="false"><i class="ri-eye-line"></i> View details</a></td>
                    <td class="text-nowrap">
                        @if ($r['pending'])
                            <button type="button" class="btn btn-sm btn-lo lo-punch" data-emp="{{ $r['emp'] }}" data-name="{{ $r['name'] }}" data-n="{{ $r['pending'] }}"><i class="ri-checkbox-circle-line"></i> Punch All ({{ $r['pending'] }})</button>
                        @elseif (! empty($r['waiting']))
                            <span class="st st-wait">{{ $r['waiting'] }} pending approval</span>
                        @else
                            <span class="st st-muted">Nothing pending</span>
                        @endif
                    </td>
                </tr>
                <tr class="det d-none" id="lo-d-{{ $r['emp'] }}"><td></td><td colspan="11">
                    <div class="py-2" style="max-width:820px">
                        <div class="small fw-semibold mb-1" style="color:#173B70">{{ $r['name'] }} – late uploads in {{ $months[$month] }}</div>
                        <table class="table table-sm mb-1">
                            <thead><tr><th>Claim</th><th>Travel Date</th><th>Upload Date</th><th class="num">Days Late</th><th class="num">Km</th><th>Status</th></tr></thead>
                            <tbody>
                            @foreach ($r['details'] as $d)
                                <tr data-exp="{{ $d['exp'] }}">
                                    <td>{{ $d['exp'] }}</td><td>{{ $d['travel'] }}</td><td>{{ $d['upload'] }}</td>
                                    <td class="num {{ $d['days'] >= 4 ? 'late4' : '' }}">{{ $d['days'] }}</td><td class="num">{{ number_format($d['km']) }}</td>
                                    <td><span class="st st-{{ $d['tone'] }}">{{ $d['status'] }}</span>@if ($d['error'])<div class="small text-danger mt-1">Not punched: {{ $d['error'] }}</div>@endif</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </td></tr>
            @empty
                <tr><td colspan="12" class="text-center text-muted py-4">No late odometer uploads for {{ $months[$month] }} with these filters.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div></div>
</div></div>

<script>
(function () {
    const PUNCH_URL = @json(route('verifier.late.odometer.punch'));
    const EMP_URL = @json(route('verifier.late.odometer.employees'));
    const MONTH = {{ (int) $month }};
    const MONTH_LABEL = @json($months[$month]);
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

    // LO-EMP-SEARCH-01 (18 Dec 2026, point 153): type part of the name or the code to find an employee. The search
    // library loads after this page's script, so it is applied once the page has fully loaded (it never was before).
    function empSearch() {
        if (!(window.jQuery && jQuery.fn.select2) || jQuery('#loEmp').hasClass('select2-hidden-accessible')) return;
        jQuery('#loEmp').select2({
            width: '100%',
            placeholder: 'All Employees',
            language: { noResults: () => 'No employee with that name or code' },
            matcher: function (params, data) {
                const term = (params.term || '').trim().toLowerCase();
                if (!term || data.id === '0') return term && data.id === '0' ? null : data;
                return String(data.text || '').toLowerCase().includes(term) ? data : null;
            },
        });
    }
    if (document.readyState === 'complete') empSearch(); else window.addEventListener('load', empSearch);

    // the employee list follows the department
    document.getElementById('loDept').addEventListener('change', function () {
        const url = EMP_URL + '?dept=' + encodeURIComponent(this.value) + '&month=' + encodeURIComponent(document.getElementById('loMonth').value);
        fetch(url, { headers: { 'Accept': 'application/json' } }).then(r => r.json()).then(j => {
            const sel = document.getElementById('loEmp');
            sel.innerHTML = '<option value="0">All Employees</option>';
            (j.employees || []).forEach(e => { const o = document.createElement('option'); o.value = e.id; o.textContent = e.label; sel.appendChild(o); });
            if (window.jQuery && jQuery.fn.select2) jQuery('#loEmp').val('0').trigger('change');
        }).catch(() => {});
    });

    document.querySelectorAll('.lo-toggle').forEach(a => a.addEventListener('click', function () {
        const row = document.querySelector(this.dataset.target);
        const open = row.classList.toggle('d-none') === false;
        this.setAttribute('aria-expanded', open ? 'true' : 'false');
        this.innerHTML = open ? '<i class="ri-eye-off-line"></i> Hide details' : '<i class="ri-eye-line"></i> View details';
    }));

    const picks = () => Array.from(document.querySelectorAll('.lo-pick:checked')).map(c => parseInt(c.value, 10));
    const refreshBulk = () => { const n = picks().length; document.getElementById('loSel').textContent = n; document.getElementById('loBulk').disabled = n === 0; };
    document.querySelectorAll('.lo-pick').forEach(c => c.addEventListener('change', refreshBulk));
    document.getElementById('loAll').addEventListener('change', function () { document.querySelectorAll('.lo-pick').forEach(c => { c.checked = this.checked; }); refreshBulk(); });

    function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

    function punch(emps, label, count) {
        Swal.fire({
            icon: 'question', title: 'Punch All?',
            html: 'Punch <b>' + count + '</b> pending late odometer ' + (count === 1 ? 'entry' : 'entries') + ' of <b>' + esc(label) + '</b> for ' + esc(MONTH_LABEL) + '.<br><span class="small text-muted">Each entry is punched with the readings already uploaded, as Verify (Running Km) would - no individual verification. An entry with changed readings or an open odometer check is not punched and goes alone to Verify (Running Km).</span>',
            showCancelButton: true, confirmButtonText: 'Punch All', confirmButtonColor: '#1261D8', cancelButtonText: 'Cancel'
        }).then(res => {
            if (!res.isConfirmed) return;
            Swal.fire({ title: 'Punching…', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
            fetch(PUNCH_URL, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                body: JSON.stringify({ month: MONTH, emp: emps }) })
                .then(async r => { const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.message || ('Server error (' + r.status + ')')); return j; })
                .then(j => {
                    let toVerify = '', failed = '';
                    (j.result || []).forEach(x => {
                        Object.entries(x.to_verify || {}).forEach(([exp, why]) => { toVerify += '<li>Claim ' + esc(exp) + ': ' + esc(why) + '</li>'; });
                        Object.entries(x.failed || {}).forEach(([exp, why]) => { failed += '<li>Claim ' + esc(exp) + ': ' + esc(why) + '</li>'; });
                    });
                    let html = '';
                    if (toVerify) html += '<div class="text-start small mb-2">Sent to Verify (Running Km) for individual verification:<ul class="mb-0">' + toVerify + '</ul></div>';
                    if (failed) html += '<div class="text-start small">Not punched (still pending here):<ul class="mb-0">' + failed + '</ul></div>';
                    if (!html) html = 'Punched. The entries now go on to the employee confirmation and verification as usual.';
                    Swal.fire({ icon: (j.failed || j.to_verify) ? 'warning' : 'success',
                        title: j.punched + ' punched' + (j.to_verify ? ', ' + j.to_verify + ' to Verify (Running Km)' : '') + (j.failed ? ', ' + j.failed + ' not punched' : ''),
                        html: html }).then(() => location.reload());
                })
                .catch(e => Swal.fire('Not punched', esc(e.message || 'Please try again.'), 'error'));
        });
    }

    document.querySelectorAll('.lo-punch').forEach(b => b.addEventListener('click', function () {
        punch([parseInt(this.dataset.emp, 10)], this.dataset.name, parseInt(this.dataset.n, 10));
    }));
    document.getElementById('loBulk').addEventListener('click', function () {
        const emps = picks();
        let n = 0; emps.forEach(id => { const b = document.querySelector('.lo-punch[data-emp="' + id + '"]'); if (b) n += parseInt(b.dataset.n, 10); });
        punch(emps, emps.length + ' selected employee' + (emps.length === 1 ? '' : 's'), n);
    });
})();
</script>
@endsection
