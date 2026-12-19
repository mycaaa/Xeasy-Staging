{{-- Point 99 (13 Dec 2026): Odometer Policy & Approval Settings - see App\Http\Controllers\admin\OdoPolicyController --}}
@extends('layouts.app')
@section('content')
<style>
    .op { --op-navy:#173B70; --op-line:#dfe4ee; --op-soft:#f5f8fc; }
    .op h4 { color:var(--op-navy); font-weight:700; margin:0; }
    .op .op-sub { color:#5b6b85; font-size:13px; max-width:78ch; }
    .op .op-box { background:#fff; border:1px solid var(--op-line); border-radius:10px; }
    .op table { font-size:13px; margin:0; }
    .op thead th { background:#eaf2ff; color:var(--op-navy); font-weight:600; vertical-align:bottom; white-space:nowrap; border-bottom:1px solid #cfe0fb; }
    .op thead th small { display:block; font-weight:400; color:#5b6b85; white-space:normal; }
    .op td { vertical-align:middle; border-color:#eef1f6; }
    .op td input[type=number] { width:76px; }
    .op td input[type=date] { width:140px; }
    .op td select { min-width:210px; }
    .op tr.op-off td:not(:first-child):not(:last-child) { opacity:.55; }
    .op tr.op-dirty { background:#fffbea; }
    .op .op-name { font-weight:600; color:#1f2d45; }
    .op .op-tag { display:inline-block; font-size:11px; padding:1px 7px; border-radius:9px; background:#e8f7ef; color:#166534; margin-left:4px; }
    .op .op-hist td { font-size:12px; }
    .op .form-switch .form-check-input { width:2.2em; }
</style>
<div class="page-content"><div class="container-fluid op">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
        <div>
            <h4><i class="ri-dashboard-3-line me-1"></i>Odometer Policy &amp; Approval Settings</h4>
            <div class="op-sub mt-1">
                Per department: how many days after the travel date an odometer may be uploaded and still be punched by the system, whether a later upload needs approval (and after how many days, by whom), and whether it waits for manual punching on Late Odometer – Pending Manual Punching.
                Employees can always upload while the month is open. Changes apply to uploads from the effective date; entries already flagged or punched keep their status.
            </div>
        </div>
        <a class="btn btn-sm btn-outline-primary" href="{{ url('verifier/late-odometer') }}"><i class="ri-timer-line"></i> Late Odometer – Pending Manual Punching</a>
    </div>
    @unless ($canEdit)
        <div class="alert alert-info py-2 small">View only – only Finance Super Admin can change these settings.</div>
    @endunless

    <div class="op-box p-3 mb-3">
        <div class="fw-semibold mb-2" style="color:#173B70">Default permitted upload days <span class="small text-muted fw-normal">(departments without their own setting below)</span></div>
        <form id="opDefaults" class="d-flex flex-wrap align-items-end gap-3">
            <div><label class="form-label small mb-1" for="opScm">Supply Chain <span class="text-muted">(HR function: {{ $scmFunctions }})</span></label>
                <div class="input-group input-group-sm" style="width:150px"><input type="number" min="0" max="30" class="form-control" id="opScm" name="scm_allowed_days" value="{{ (int) ($late->scm_allowed_days ?? 0) }}" @disabled(! $canEdit)><span class="input-group-text">days</span></div></div>
            <div><label class="form-label small mb-1" for="opOther">Other departments</label>
                <div class="input-group input-group-sm" style="width:150px"><input type="number" min="0" max="30" class="form-control" id="opOther" name="other_allowed_days" value="{{ (int) ($late->other_allowed_days ?? 1) }}" @disabled(! $canEdit)><span class="input-group-text">days</span></div></div>
            <div class="small text-muted pb-1">0 = same day, 1 = next day.</div>
            @if ($hasScmApprover)
            <div><label class="form-label small mb-1" for="opScmAppr">Supply Chain late-upload approver <span class="text-muted">(employee code)</span></label>
                <div class="d-flex align-items-center gap-2"><input class="form-control form-control-sm" style="width:110px" id="opScmAppr" name="scm_approver_code" value="{{ $scmApprover['code'] ?? '' }}" placeholder="e.g. 140" @disabled(! $canEdit)>
                <span class="small {{ $scmApprover && ! $scmApprover['active'] ? 'text-danger' : 'text-muted' }}">{{ $scmApprover ? $scmApprover['name'].($scmApprover['active'] ? '' : ' (not active)') : 'not set - the department rule applies' }}</span></div>
                <div class="small text-muted">Gives the final approval of late / back-dated odometer uploads of Supply Chain employees (after the reporting manager).</div></div>
            @endif
            @if ($canEdit)<button type="submit" class="btn btn-sm btn-primary">Save defaults</button>@endif
        </form>
    </div>

    {{-- Point 164 (19 Dec 2026): special relaxation of upload timelines --}}
    @if ($relaxReady)
    <div class="op-box p-3 mb-3">
        <div class="fw-semibold mb-1" style="color:#173B70">Special relaxation <span class="small text-muted fw-normal">(temporary – all departments of this company)</span></div>
        <div class="small text-muted mb-2" style="max-width:90ch">Odometer entries of the dates below that are uploaded on or before “Upload allowed up to” are not treated as late uploads for the ticked rule. Entries already waiting are released when you save. Approved, rejected or already punched entries are not changed.</div>
        @if ($canEdit)
        <form id="opRelax" class="row g-2 align-items-end mb-2">
            <div class="col-md-4"><label class="form-label small mb-1" for="rxName">Relaxation name</label><input class="form-control form-control-sm" id="rxName" name="name" maxlength="150" required placeholder="e.g. December 2026 – System Maintenance Relaxation"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="rxFrom">Odometer date – from</label><input type="date" class="form-control form-control-sm" id="rxFrom" name="odo_from" required></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="rxTo">Odometer date – to</label><input type="date" class="form-control form-control-sm" id="rxTo" name="odo_to" required></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="rxUntil">Upload allowed up to</label><input type="date" class="form-control form-control-sm" id="rxUntil" name="upload_until" required></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-1" for="rxCo">Applicable company</label><select class="form-select form-select-sm" id="rxCo" name="companies"><option value="this">This company only</option><option value="both" selected>VNR &amp; VVNR</option></select></div>
            <div class="col-md-4"><label class="form-label small mb-1" for="rxDept">Applicable departments <span class="text-muted">(none chosen = all)</span></label>
                <select class="form-select form-select-sm" id="rxDept" name="departments[]" multiple size="3">@foreach ($departments as $d)<option value="{{ $d->id }}">{{ $d->department_name }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label small mb-1" for="rxEmp">Applicable employees <span class="text-muted">(codes; blank = all)</span></label><input class="form-control form-control-sm" id="rxEmp" name="employees" placeholder="e.g. 329, V2583"></div>
            <div class="col-md-5 small">
                <div class="form-check"><input class="form-check-input" type="checkbox" id="rxSkip" checked><label class="form-check-label" for="rxSkip">Waive additional late-upload approval</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" id="rxOnTime"><label class="form-check-label" for="rxOnTime">Relax regular upload timelines / override manual punching (Finance decision) – counted as on time, punched by the system</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" checked disabled><label class="form-check-label text-muted">Automatically expires after “Upload allowed up to”</label></div>
            </div>
            <div class="col-md-9"><label class="form-label small mb-1" for="rxReason">Reason for relaxation</label><input class="form-control form-control-sm" id="rxReason" name="reason" maxlength="255" required placeholder="e.g. Xeasy server maintenance and system downtime"></div>
            <div class="col-md-3"><button type="submit" class="btn btn-sm btn-primary w-100">Save relaxation</button></div>
            <div class="col-12 small text-muted">OCR correction, readings changed by the employee and verification are not waived by any of these.</div>
        </form>
        @endif
        <div class="table-responsive">
            <table class="table table-sm">
                <thead><tr><th>Name</th><th>Odometer dates</th><th>Upload allowed up to</th><th>Applies to</th><th>Relaxed</th><th>Reason</th><th>Released when saved</th><th>Set / changed by</th><th>Status</th>@if ($canEdit)<th></th>@endif</tr></thead>
                <tbody>
                @forelse ($relaxations as $r)
                    @php $live = (int) $r->is_active === 1 && \Carbon\Carbon::parse($r->upload_until)->endOfDay()->isFuture(); @endphp
                    <tr data-rx="{{ $r->id }}" data-name="{{ $r->name ?? '' }}" data-reason="{{ $r->reason }}" data-until="{{ substr((string) $r->upload_until, 0, 10) }}">
                        <td>{{ $r->name ?? '—' }}</td>
                        <td class="text-nowrap">{{ \Carbon\Carbon::parse($r->odo_from)->format('d-m-Y') }} – {{ \Carbon\Carbon::parse($r->odo_to)->format('d-m-Y') }}</td>
                        <td class="text-nowrap">{{ \Carbon\Carbon::parse($r->upload_until)->format('d-m-Y') }}</td>
                        <td class="small">{{ ($r->department_names ?? '') ?: 'All departments' }}<br>{{ ($r->employee_codes ?? '') ? 'Employees: '.$r->employee_codes : 'All employees' }}</td>
                        <td>{{ implode(', ', array_filter([(int) $r->skip_approval ? 'Approval waived' : null, (int) $r->treat_on_time ? 'On time (no manual punching)' : null])) }}</td>
                        <td>{{ $r->reason }}</td>
                        <td>{{ (int) $r->released }}</td>
                        <td>{{ $r->created_by_name }}<div class="small text-muted">{{ \Carbon\Carbon::parse($r->created_at)->format('d-m-Y H:i') }}</div>@if (! empty($r->updated_by_name))<div class="small text-muted">changed: {{ $r->updated_by_name }}, {{ \Carbon\Carbon::parse($r->updated_at)->format('d-m-Y H:i') }}</div>@endif</td>
                        <td>@if ((int) $r->is_active !== 1)<span class="badge bg-secondary-subtle text-secondary">Switched off</span>@elseif ($live)<span class="badge bg-success-subtle text-success">Active</span>@else<span class="badge bg-light text-muted">Ended</span>@endif</td>
                        @if ($canEdit)<td class="text-nowrap">@if ((int) $r->is_active === 1)<button type="button" class="btn btn-sm btn-outline-primary rx-edit" data-id="{{ $r->id }}">Edit</button> <button type="button" class="btn btn-sm btn-outline-danger rx-end" data-id="{{ $r->id }}">Switch off</button>@endif</td>@endif
                    </tr>
                @empty
                    <tr><td colspan="10" class="text-muted text-center py-2">No special relaxation.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @endif

    <div class="op-box mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-2 border-bottom">
            <div class="fw-semibold ps-1" style="color:#173B70">Department-wise settings</div>
            <div class="d-flex gap-2 align-items-center">
                <label class="small text-muted" for="opFind">Find</label>
                <input id="opFind" class="form-control form-control-sm" style="width:220px" placeholder="Department name">
                <div class="form-check form-check-inline small mb-0"><input class="form-check-input" type="checkbox" id="opOnlySet"><label class="form-check-label" for="opOnlySet">Only departments with a setting</label></div>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr>
                    <th>Department</th>
                    <th>Permitted upload<small>days after travel date; blank = default</small></th>
                    <th>Late upload approval<small>required?</small></th>
                    <th>Approval needed after<small>days from travel date</small></th>
                    <th>Approval authority</th>
                    <th>Manual punching<small>late uploads wait for Punch All</small></th>
                    <th>Status</th>
                    <th>Effective from</th>
                    <th></th>
                </tr></thead>
                <tbody>
                @foreach ($departments as $d)
                    @php $s = $settings[$d->id] ?? null; @endphp
                    <tr data-dept="{{ $d->id }}" data-name="{{ strtolower($d->department_name) }}" data-set="{{ $s ? 1 : 0 }}" class="{{ $s && (int) $s->is_active ? '' : 'op-off' }}">
                        <td class="op-name">{{ $d->department_name }}@if ($s && (int) $s->is_active && (int) ($s->approval_required ?? 0))<span class="op-tag">approval</span>@endif</td>
                        <td><input type="number" min="0" max="30" class="form-control form-control-sm" name="auto_punch_days" value="{{ $s->auto_punch_days ?? '' }}" placeholder="default" aria-label="Permitted upload days for {{ $d->department_name }}" @disabled(! $canEdit)></td>
                        <td><div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" name="approval_required" value="1" @checked($s && (int) ($s->approval_required ?? 0)) aria-label="Late upload approval required for {{ $d->department_name }}" @disabled(! $canEdit)></div></td>
                        <td><input type="number" min="0" max="60" class="form-control form-control-sm" name="delayed_day" value="{{ $s->delayed_day ?? '' }}" aria-label="Approval needed after days for {{ $d->department_name }}" @disabled(! $canEdit)></td>
                        <td><select class="form-select form-select-sm" name="approval_type" aria-label="Approval authority for {{ $d->department_name }}" @disabled(! $canEdit)>
                            <option value="">—</option>
                            @foreach ($approvers as $k => $l)<option value="{{ $k }}" @selected(($s->approval_type ?? '') === $k)>{{ $l }}</option>@endforeach
                        </select></td>
                        <td><div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" name="manual_punch_required" value="1" @checked(! $s || (int) ($s->manual_punch_required ?? 1)) aria-label="Manual punching required for {{ $d->department_name }}" @disabled(! $canEdit)></div></td>
                        <td><select class="form-select form-select-sm" name="is_active" style="min-width:100px" aria-label="Status for {{ $d->department_name }}" @disabled(! $canEdit)>
                            <option value="1" @selected($s && (int) $s->is_active)>Active</option><option value="0" @selected(! $s || ! (int) $s->is_active)>Inactive</option>
                        </select></td>
                        <td><input type="date" class="form-control form-control-sm" name="effective_date" value="{{ $s && $s->effective_date ? substr((string) $s->effective_date, 0, 10) : '' }}" aria-label="Effective date for {{ $d->department_name }}" @disabled(! $canEdit)></td>
                        <td class="text-nowrap">@if ($canEdit)<button type="button" class="btn btn-sm btn-primary op-save" disabled>Save</button> <button type="button" class="btn btn-sm btn-light op-cancel" disabled>Cancel</button>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="op-box">
        <div class="fw-semibold p-2 ps-3 border-bottom" style="color:#173B70">Change history <span class="small text-muted fw-normal">(latest on top)</span></div>
        <div class="table-responsive" style="max-height:360px">
            <table class="table table-sm op-hist">
                <thead><tr><th>Changed on</th><th>Department</th><th>Setting</th><th>Old value</th><th>New value</th><th>Effective from</th><th>Changed by</th></tr></thead>
                <tbody>
                @php
                    $labels = ['auto_punch_days' => 'Permitted upload days', 'approval_required' => 'Approval required', 'delayed_day' => 'Approval needed after (days)',
                        'approval_type' => 'Approval authority', 'manual_punch_required' => 'Manual punching', 'is_active' => 'Status', 'effective_date' => 'Effective from', 'relaxation' => 'Special relaxation'];
                    $show = function ($f, $v) use ($approvers) {
                        if ($v === null || $v === '') return $f === 'auto_punch_days' ? 'default' : '—';
                        if (in_array($f, ['approval_required', 'manual_punch_required'], true)) return (int) $v ? 'Yes' : 'No';
                        if ($f === 'is_active') return (int) $v ? 'Active' : 'Inactive';
                        if ($f === 'approval_type') return $approvers[$v] ?? $v;
                        if ($f === 'relaxation') return $v;
                        return $v;
                    };
                @endphp
                @forelse ($history as $h)
                    <tr><td class="text-nowrap">{{ \Carbon\Carbon::parse($h->created_at)->format('d-m-Y H:i') }}</td><td>{{ $h->department_name }}</td><td>{{ $labels[$h->field] ?? $h->field }}</td>
                        <td>{{ $show($h->field, $h->old_value) }}</td><td>{{ $show($h->field, $h->new_value) }}</td>
                        <td class="text-nowrap">{{ $h->effective_date ? \Carbon\Carbon::parse($h->effective_date)->format('d-m-Y') : '' }}</td><td>{{ $h->changed_by_name }}</td></tr>
                @empty
                    <tr><td colspan="7" class="text-muted text-center py-3">No changes yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div></div>
@endsection
@push('scripts')
<script>
$(function () {
    const CSRF = $('meta[name="csrf-token"]').attr('content');
    const SAVE = @json(url('odo-policy')) + '/';
    const val = $tr => ({
        auto_punch_days: $tr.find('[name=auto_punch_days]').val(),
        approval_required: $tr.find('[name=approval_required]').is(':checked') ? 1 : 0,
        delayed_day: $tr.find('[name=delayed_day]').val(),
        approval_type: $tr.find('[name=approval_type]').val(),
        manual_punch_required: $tr.find('[name=manual_punch_required]').is(':checked') ? 1 : 0,
        is_active: $tr.find('[name=is_active]').val(),
        effective_date: $tr.find('[name=effective_date]').val(),
    });
    $('tr[data-dept]').each(function () { $(this).data('orig', JSON.stringify(val($(this)))); });
    const mark = $tr => {
        const dirty = JSON.stringify(val($tr)) !== $tr.data('orig');
        $tr.toggleClass('op-dirty', dirty).find('.op-save, .op-cancel').prop('disabled', !dirty);
    };
    $(document).on('input change', 'tr[data-dept] :input', function () {
        const $tr = $(this).closest('tr');
        // switching approval on needs an approver and a threshold; switching the row on needs a date
        if (this.name === 'approval_required' && this.checked) {
            if (!$tr.find('[name=approval_type]').val()) $tr.find('[name=approval_type]').val('hod_level');
            if ($tr.find('[name=delayed_day]').val() === '') $tr.find('[name=delayed_day]').val(3);
        }
        if (this.name === 'is_active' && this.value === '1' && !$tr.find('[name=effective_date]').val()) $tr.find('[name=effective_date]').val(new Date().toISOString().slice(0, 10));
        mark($tr);
    });
    $(document).on('click', '.op-cancel', function () {
        const $tr = $(this).closest('tr'), o = JSON.parse($tr.data('orig'));
        Object.entries(o).forEach(([k, v]) => {
            const $i = $tr.find('[name=' + k + ']');
            $i.is(':checkbox') ? $i.prop('checked', Number(v) === 1) : $i.val(v);
        });
        mark($tr);
    });
    $(document).on('click', '.op-save', function () {
        const $tr = $(this).closest('tr'), $b = $(this).prop('disabled', true).text('Saving…');
        $.ajax({url: SAVE + $tr.data('dept'), method: 'POST', data: val($tr), headers: {'X-CSRF-TOKEN': CSRF, Accept: 'application/json'}})
            .done(r => { Swal.fire({icon: 'success', title: 'Saved', text: r.message}).then(() => location.reload()); })
            .fail(x => { Swal.fire('Not saved', (x.responseJSON && (Object.values(x.responseJSON.errors || {}).flat().join(' ') || x.responseJSON.message)) || 'Please try again.', 'error'); $b.prop('disabled', false).text('Save'); });
    });
    $('#opDefaults').on('submit', function (e) {
        e.preventDefault();
        $.ajax({url: @json(route('odo.policy.defaults')), method: 'POST', data: $(this).serialize(), headers: {'X-CSRF-TOKEN': CSRF, Accept: 'application/json'}})
            .done(r => Swal.fire({icon: 'success', title: 'Saved', text: r.message}).then(() => location.reload()))
            .fail(x => Swal.fire('Not saved', (x.responseJSON && (Object.values(x.responseJSON.errors || {}).flat().join(' ') || x.responseJSON.message)) || 'Please try again.', 'error'));
    });
    // point 164: special relaxation
    $('#opRelax').on('submit', function (e) {
        e.preventDefault();
        const $f = $(this), $b = $f.find('button[type=submit]').prop('disabled', true);
        const data = $f.serializeArray();
        data.push({name: 'skip_approval', value: $('#rxSkip').is(':checked') ? 1 : 0}, {name: 'treat_on_time', value: $('#rxOnTime').is(':checked') ? 1 : 0});
        $.ajax({url: @json(route('odo.policy.relax')), method: 'POST', data: $.param(data), headers: {'X-CSRF-TOKEN': CSRF, Accept: 'application/json'}})
            .done(r => Swal.fire({icon: 'success', title: 'Saved', text: r.message}).then(() => location.reload()))
            .fail(x => { Swal.fire('Not saved', (x.responseJSON && (Object.values(x.responseJSON.errors || {}).flat().join(' ') || x.responseJSON.message)) || 'Please try again.', 'error'); $b.prop('disabled', false); });
    });
    $(document).on('click', '.rx-edit', function () {
        const $tr = $(this).closest('tr'), id = $(this).data('id');
        const esc = v => $('<div>').text(v || '').html();
        Swal.fire({title: 'Edit relaxation', html:
            '<input id="rxeName" class="swal2-input" placeholder="Name" value="' + esc($tr.data('name')) + '">' +
            '<input id="rxeReason" class="swal2-input" placeholder="Reason" value="' + esc($tr.data('reason')) + '">' +
            '<label class="d-block small mt-2">Upload allowed up to</label><input id="rxeUntil" type="date" class="swal2-input" value="' + esc($tr.data('until')) + '">',
            showCancelButton: true, confirmButtonText: 'Save', preConfirm: () => ({name: $('#rxeName').val(), reason: $('#rxeReason').val(), upload_until: $('#rxeUntil').val()})})
            .then(c => { if (!c.isConfirmed) return;
                $.ajax({url: @json(url('odo-policy/relaxation')) + '/' + id + '/update', method: 'POST', data: c.value, headers: {'X-CSRF-TOKEN': CSRF, Accept: 'application/json'}})
                    .done(r => Swal.fire({icon: 'success', title: 'Saved', text: r.message}).then(() => location.reload()))
                    .fail(x => Swal.fire('Not saved', (x.responseJSON && (Object.values(x.responseJSON.errors || {}).flat().join(' ') || x.responseJSON.message)) || 'Please try again.', 'error'));
            });
    });
    $(document).on('click', '.rx-end', function () {
        const id = $(this).data('id');
        Swal.fire({icon: 'question', title: 'Switch off this relaxation?', text: 'Uploads from now on follow the normal rule. Entries already released stay released.', showCancelButton: true, confirmButtonText: 'Switch off'})
            .then(c => { if (!c.isConfirmed) return;
                $.ajax({url: @json(url('odo-policy/relaxation')) + '/' + id + '/end', method: 'POST', headers: {'X-CSRF-TOKEN': CSRF, Accept: 'application/json'}})
                    .done(r => Swal.fire({icon: 'success', title: 'Done', text: r.message}).then(() => location.reload()))
                    .fail(x => Swal.fire('Not changed', (x.responseJSON && x.responseJSON.message) || 'Please try again.', 'error'));
            });
    });
    const filter = () => {
        const q = $('#opFind').val().toLowerCase().trim(), only = $('#opOnlySet').is(':checked');
        $('tr[data-dept]').each(function () {
            const $t = $(this);
            $t.toggle((!q || $t.data('name').includes(q)) && (!only || $t.data('set') === 1));
        });
    };
    $('#opFind').on('input', filter); $('#opOnlySet').on('change', filter);
});
</script>
@endpush
