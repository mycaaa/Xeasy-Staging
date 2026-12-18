{{-- BTC-V2 (19 Nov 2026): the BTC case window, shared by the BTC Request page and the Finance screens (Bill Upload,
     Data Extraction, Verifier 1, Finance Approval, Treasury). Needs: $statuses, $tdsSections, $tdsNatures,
     $tdsNatureByCategory, $vendors, $vendorTypesByCategory, $showFlow (BtcController::caseWindowData()). --}}
<style>
    .btc-step { display: inline-block; padding: 2px 8px; border-radius: 10px; background: #eef2ff; margin: 2px 0; font-size: 11px; }
    .btc-step.done { background: #dcfce7; } .btc-step.now { background: #dde6ff; color: #1e3a8a; }
    .btc-log { font-size: 11px; border-left: 2px solid #c7d2fe; padding-left: 8px; margin-bottom: 6px; }
    .btc-label { font-size: 11px; color: #6b7280; margin-bottom: 0; }
    .btc-val { font-size: 13px; }
    #btcCaseModal .modal-xl { max-width: min(96vw, 1600px); }
    /* point 96 part B: the Punch Screen workspace (desktop 1366x768 and 1920x1080) */
    #btcCaseModal .btc-ws-dialog { max-width: none; }
    #btcCaseModal .btc-ws-dialog .modal-body { padding: 0; overflow: hidden; }
    .btc-ws { display: grid; grid-template-columns: 40% 60%; grid-template-rows: 1fr auto; height: calc(100vh - 52px); }
    .btc-ws-left { grid-row: 1; background: #eef0f3; display: flex; flex-direction: column; min-height: 0; border-right: 1px solid #dfe3e8; }
    .btc-ws-vtools { display: flex; gap: 6px; align-items: center; justify-content: space-between; padding: 6px 8px; background: #f7f8fa; border-bottom: 1px solid #dfe3e8; }
    .btc-ws-canvas { flex: 1; overflow: auto; padding: 10px; min-height: 0; }
    .btc-ws-canvas iframe { min-height: 100%; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
    .btc-ws-right { grid-row: 1; display: flex; flex-direction: column; min-height: 0; }
    .btc-ws-tabs { padding: 6px 10px 0; background: #fff; flex-shrink: 0; }
    .btc-ws-tabs .nav-link { font-size: 13px; padding: 6px 12px; }
    .btc-ws-scroll { flex: 1; overflow: auto; padding: 10px 12px 16px; min-height: 0; background: #fbfbfc; }
    .btc-ws-bar { grid-column: 1 / span 2; border-top: 1px solid #dfe3e8; background: #fff; padding: 8px 12px; box-shadow: 0 -2px 6px rgba(0,0,0,.04); }
    .btc-ws-other { border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px; margin-bottom: 8px; background: #fafafa; max-height: 40vh; overflow: auto; }
    .btc-ws-card { background: #fff; border: 1px solid #e6e8ec; border-radius: 6px; padding: 10px 12px; margin-bottom: 10px; }
    .btc-ws-card-h { font-weight: 600; font-size: 13px; color: #1f2a44; margin-bottom: 8px; display: flex; align-items: center; gap: 6px; }
    .btc-ws-letter { display: inline-grid; place-items: center; width: 20px; height: 20px; border-radius: 4px; background: #1f2a44; color: #fff; font-size: 11px; }
    .btc-ws-letter:empty { display: none; }
    .btc-ws-amount { background: #f3f6fb; border: 1px solid #dbe3f1; border-radius: 6px; padding: 6px 12px; }
    .btc-ws-amount-v { font-size: 22px; font-weight: 700; color: #12305b; font-variant-numeric: tabular-nums; }
    .btc-ws-kv { min-width: 110px; }
    .btc-ws-chip { display: inline-block; padding: 1px 8px; border-radius: 10px; background: #eef0f3; font-size: 11.5px; }
    .btc-ws-chip--ok { background: #dcfce7; color: #14532d; } .btc-ws-chip--warn { background: #fef3c7; color: #78350f; } .btc-ws-chip--bad { background: #fee2e2; color: #7f1d1d; }
    .btc-ws-src { font-size: 10px; padding: 0 5px; border-radius: 3px; background: #e0e7ff; color: #3730a3; font-weight: 500; }
    .btc-ws-src--m { background: #dcfce7; color: #14532d; } .btc-ws-src--s { background: #fef3c7; color: #78350f; } .btc-ws-src--r { background: #f3e8ff; color: #581c87; }
</style>
{{-- Case detail / actions --}}
<div class="modal fade" id="btcCaseModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-fullscreen-lg-down"><div class="modal-content">
        <div class="modal-header py-2"><h6 class="modal-title" id="btcCaseTitle">Case</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body" id="btcCaseBody"></div>
    </div></div>
</div>
@push('scripts')
<script>
$(function () {
    const CSRF = $('meta[name="csrf-token"]').attr('content');
    const BTC_VENDORS = @json($vendors);
    const BTC_VENDOR_TYPES = @json($vendorTypesByCategory);
    const READER = @json((bool) config('btc.reader.enabled', true) && \Illuminate\Support\Facades\Route::has('btc.reader.read'));
    // BTC-READER-01: fill the empty bill fields from the invoice (chosen file, else the bill attached to the case)
    $(document).on('click', '.btc-read-inv', function () {
        const $f = $(this).closest('form'), $b = $(this), $m = $f.find('.btc-read-msg');
        const fd = new FormData(); fd.append('case_id', $f.data('case') || '');
        $f.find('input[name="file_kinds[]"]').each(function () { if (this.value === 'bill') { const fi = $(this).next('input[type=file]')[0]; if (fi && fi.files[0]) fd.append('file', fi.files[0]); } });
        $b.prop('disabled', true); $m.removeClass('text-danger text-success').addClass('text-muted').text('Reading the invoice…');
        $.ajax({url: @json(\Illuminate\Support\Facades\Route::has('btc.reader.read') ? route('btc.reader.read') : ''), method: 'POST', data: fd, processData: false, contentType: false, headers: {'X-CSRF-TOKEN': CSRF}})
            .done(function (r) {
                if (!r.success) { $m.removeClass('text-muted').addClass('text-danger').text(r.message || 'Could not read the invoice; enter the details.'); return; }
                const filled = [], kept = [];
                Object.entries(r.fields || {}).forEach(([k, v]) => { const $i = $f.find('[name="' + k + '"]'); if (!$i.length) return; if (String($i.val() || '').trim() === '' || $i.val() === '0') { $i.val(v); filled.push(k.replace(/_/g, ' ')); } else if (String($i.val()) !== String(v)) { kept.push(k.replace(/_/g, ' ') + ' (invoice: ' + v + ')'); } });
                $m.removeClass('text-muted').addClass('text-success').text((filled.length ? 'Filled: ' + filled.join(', ') + '. ' : 'Nothing new to fill. ') + (kept.length ? 'Kept what you typed for ' + kept.join('; ') + '. ' : '') + 'Check before saving.');
            })
            .fail(function (x) { $m.removeClass('text-muted').addClass('text-danger').text((x.responseJSON && (x.responseJSON.message)) || 'Could not read the invoice; enter the details.'); })
            .always(function () { $b.prop('disabled', false); });
    });
    const STATUS = @json($statuses);
    const TONES = @json((array) config('btc.status_tones'));   // BTC-UI-01: colour family of the status pill
    const TRIP_CATS = @json((array) config('btc.trip_categories', ['air', 'train']));   // BTC-TRIP-01
    const BOOKING_TYPES = @json((array) config('btc.booking_types', []));
    const BUS_CLASSES = @json((array) config('btc.bus_classes', []));   // BTC-BUS-01
    // BTC-VEH-01 / BTC-RET-01 / BTC-HOTEL-37 (27 Nov 2026, testing points 36-39)
    const VEH_CATS = @json((array) config('btc.vehicle_categories', ['vehicle'])), VEH_TYPES = @json((array) config('btc.vehicle_types', ['Sedan', 'SUV']));
    const BOOKING_TYPE_CATS = @json((array) config('btc.booking_type_categories', ['air']));   // BTC-TRIP-02: Air only (testing point 28)
    const TDS = @json($tdsSections);
    const NATURES = @json($tdsNatures ?? []); // BTC-TDS-01
    const NATURE_BY_CAT = @json($tdsNatureByCategory ?? []);
    @php($focusX = ['expense_types' => \App\Services\Btc\FocusLedgers::expenseTypes(), 'expense_type_by_category' => config('btc.focus_export.expense_type_by_category', []), 'activity_types' => \App\Services\Btc\FocusLedgers::activityTypes(), 'activity_heads' => \App\Services\Btc\FocusLedgers::heads()])
    const FOCUSX = @json($focusX); // BTC-FOCUS-01
    const fmt = v => (v === null || v === undefined || v === '') ? '' : Number(v).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const esc = s => $('<div>').text(s ?? '').html();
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
    $(document).on('input', '#btcActForm input[type=number]', function () {
        $(this).attr({min: 0, max: BTC_AMT_MAX});
        const $f = $(this).closest('form'); const ok = checkAmounts($f);
        $f.find('#btcDo').prop('disabled', !ok);
    });
    // case detail
    const SHOW_FLOW = @json($showFlow);   // BTC-REQ-08
    const SHORT_TONES_W = @json((array) config('btc.short_tones'));   // BTC-MYREQ-01 (testing point 32)
    // BTC-V2 (19 Nov 2026): the revised stages
    const FLOW_A = ['booked', 'bill_with_dms', 'bill_with_finance', 'pending_receipt'];
    const FLOW = ['bill_submitted', 'extracted', 'finance_verified', 'focus_done', 'fin_approved', 'paid', 'closed'];
    const kv = (l, v) => v ? `<div class="col-md-3"><p class="btc-label">${l}</p><div class="btc-val">${v}</div></div>` : '';
    // BTC-FIN-02: Dr/Cr lines as a table
    const journalTable = (lines) => `<table class="table table-sm table-bordered small mb-0"><tr class="table-light"><th>Ledger</th><th>Sub-ledger</th><th class="text-end">Debit ₹</th><th class="text-end">Credit ₹</th><th>TDS</th></tr>${lines.map(l => `<tr><td>${esc(l.ledger)}</td><td>${esc(l.sub)}</td><td class="text-end">${l.dr ? fmt(l.dr) : ''}</td><td class="text-end">${l.cr ? fmt(l.cr) : ''}</td><td>${esc(l.tds)}</td></tr>`).join('')}<tr class="fw-semibold"><td colspan="2">Total</td><td class="text-end">${fmt(lines.reduce((s, l) => s + Number(l.dr || 0), 0))}</td><td class="text-end">${fmt(lines.reduce((s, l) => s + Number(l.cr || 0), 0))}</td><td></td></tr></table>`;
    // point 104 (15 Dec 2026): choosing the vendor fills its mobile / e-mail from the hotel master (only empty boxes, or
    // boxes filled by the previous choice - what the admin typed is kept)
    $(document).on('change', '.btc-vpick', function () {
        const v = BTC_VENDORS.find(x => String(x.id) === String(this.value)) || {}, $f = $(this).closest('form');
        [['vendor_contact_mobile', v.mobile], ['vendor_contact_email', v.email], ['vendor_contact_name', v.contact]].forEach(([n, val]) => {
            const $i = $f.find('[name=' + n + ']');
            if ($i.length && (!$i.val() || $i.data('auto') === $i.val())) { $i.val(val || ''); $i.data('auto', val || ''); }
        });
    });
    // BTC-REQ-19 (17 Nov 2026): vendor chosen from the vendor list (searchable), or a new name typed
    const vendorPick = (c) => {
        const want = BTC_VENDOR_TYPES[c.category] || [];
        const list = BTC_VENDORS.filter(v => !want.length || v.types.some(t => want.includes(t)));
        // BTC-RET-01 (testing points 38 / 39): "hotel" only on a Hotel request
        const what = c.category === 'hotel' ? 'Hotel' : (VEH_CATS.includes(c.category) ? 'Vehicle agency' : (['air', 'train', 'bus'].includes(c.category) ? 'Travel agent / vendor' : 'Vendor'));
        return `<div class="col-md-5"><label class="btc-label">${what} (from the vendor list) <span class="text-danger">*</span></label><select class="form-select form-select-sm btc-vpick" name="vendor_id"><option value="">— not listed: type the name —</option>${list.map(v => `<option value="${v.id}" ${(c.vendor_id && String(v.id) === String(c.vendor_id)) || (v.code && v.code === c.vendor_code) ? 'selected' : ''}>${esc(v.name + (v.gst ? ' · ' + v.gst : ''))}</option>`).join('')}</select></div>
            <div class="col-md-4"><label class="btc-label">or vendor name <span class="text-danger">*</span> (<a href="https://connect.vnrin.in/register" target="_blank" rel="noopener">register</a>)</label><input class="form-control form-control-sm" name="vendor_name" value="${c.vendor_id ? '' : esc(c.vendor_name || '')}"></div>`;
    };
    // BTC-V2 Step 2: the Finance data format, filled from the invoice; correct what was read wrongly
    // BTC-SCAN-01 (19 Nov 2026): the punch form of the bill type - the fields as printed on the bill
    // BTC-PUNCH-02 (25 Nov 2026, testing point 17): the punch form in the layout of the spec - header fields, then the
    // tables of the type (journey legs with their fare table, rooms, line items) with add / remove rows and totals
    function punchForm(c, d) {
        const P = d.punch; if (!P) return '';
        const isDate = k => /Date$|Date\/Time$/i.test(k) || k === 'Date';
        const cell = (name, k, l, v, nums, w) => {
            const n = (nums || []).includes(k), date = isDate(k); v = v || ''; if (date && /^\d{4}-\d{2}-\d{2}/.test(v)) v = v.substring(0, 10);
            return `<div class="${w}"><label class="btc-label">${esc(l)}</label><input class="form-control form-control-sm btc-pf" data-k="${esc(k)}" name="${name}" type="${date && /^\d{4}-\d{2}-\d{2}$/.test(v || '2000-01-01') ? 'date' : (n ? 'number' : 'text')}" ${n ? 'step="0.01"' : ''} value="${esc(v)}"></div>`;
        };
        const head = Object.entries(P.fields).map(([k, l]) => cell(`punch[${k}]`, k, l + ((P.manual || []).includes(k) ? '' : ''), P.values[k], P.numbers, /Address|Particular|Purpose/.test(k) ? 'col-md-6 col-lg-4' : 'col-md-3 col-lg-2')).join('');
        const tables = Object.entries(P.table_defs || {}).map(([t, td]) => {
            const rows = (P.tables || {})[t] || [];
            const rowHtml = (r, i) => td.block
                ? `<div class="border rounded p-2 mb-2 btc-prow" data-t="${t}"><div class="d-flex justify-content-between"><b class="small">${esc(td.title)} <span class="btc-pno">${i + 1}</span></b><button type="button" class="btn btn-link btn-sm p-0 text-danger btc-pdel">remove</button></div><div class="row g-2">${Object.entries(td.cols).map(([k, l]) => cell(`punch[_t][${t}][${i}][${k}]`, k, l, r[k], td.numbers, k === 'Passenger Details' || k === 'Employees' ? 'col-md-4' : 'col-md-2')).join('')}</div></div>`
                : `<tr class="btc-prow" data-t="${t}">${Object.keys(td.cols).map(k => { const n = (td.numbers || []).includes(k); return `<td><input class="form-control form-control-sm btc-pf" data-k="${esc(k)}" name="punch[_t][${t}][${i}][${esc(k)}]" ${n ? 'type="number" step="0.01"' : (isDate(k) ? 'type="date"' : '')} value="${esc((r[k] || '').substring(0, isDate(k) && /^\d{4}-/.test(r[k] || '') ? 10 : 300))}" style="min-width:${n ? 80 : 110}px"></td>`; }).join('')}<td><button type="button" class="btn btn-link btn-sm p-0 text-danger btc-pdel">x</button></td></tr>`;
            const body = td.block ? rows.map(rowHtml).join('') : `<div class="table-responsive"><table class="table table-sm table-bordered small mb-1"><thead class="table-light"><tr>${Object.values(td.cols).map(l => `<th class="text-nowrap">${esc(l)}</th>`).join('')}<th></th></tr></thead><tbody>${rows.map(rowHtml).join('')}</tbody></table></div>`;
            return `<div class="col-12 btc-ptable" data-t="${t}" data-block="${td.block ? 1 : 0}"><div class="fw-semibold small mt-2">${esc(td.title)}</div>${body}
                <button type="button" class="btn btn-sm btn-link px-0 btc-padd" data-t="${t}">+ add ${td.block ? 'leg / line item' : 'row'}</button> <span class="small text-muted btc-ptot" data-t="${t}"></span>
                <template class="btc-ptpl" data-t="${t}">${rowHtml(Object.fromEntries(Object.keys(td.cols).map(k => [k, ''])), '__I__')}</template></div>`;
        }).join('');
        return `<div class="col-12"><div class="fw-semibold small mt-1">Punch form: ${esc(P.title)} <span class="text-muted fw-normal">- as printed on the bill${P.saved ? '' : ' (filled from the bill reader; check each field)'}</span></div></div>${head}${tables}
            <div class="col-12 small text-muted" id="btcPunchTotals"></div>`;
    }
    // BTC-FLOW-18 / BTC-FOCUS-05 (25 Nov 2026, testing points 18 / 19): on the Punch Screen - employees from the Employee
    // Master, the activity, the narration mode and remark; then Focus Export
    function punchFocusInputs(c, d) {
        const P = d.punch || {}, pax = d.focus_pax || {};
        const opts = Object.entries(pax).map(([code, name]) => `<option value="${esc(code)}" selected>${esc(code + ' - ' + name)}</option>`).join('');
        return `<div class="col-12"><div class="fw-semibold small mt-2">Focus entry <span class="text-muted fw-normal">- employees and activity; then Focus Export makes the JV import rows</span></div></div>
            <div class="col-md-6"><label class="btc-label">Employee(s) on this bill (code or name, from the Employee Master) <span class="text-danger">*</span></label><select class="form-select form-select-sm btc-fx" name="pax[]" id="btcPunchPax" multiple>${opts}</select></div>
            <div class="col-md-3"><label class="btc-label">Type of expense</label><select class="form-select form-select-sm btc-fx" name="focus_expense_type">${(FOCUSX.expense_types || []).map(t => `<option ${t === (c.focus_expense_type || (FOCUSX.expense_type_by_category || {})[c.category]) ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></div>
            <div class="col-md-3"><label class="btc-label">Activity (type of activity)</label><input class="form-control form-control-sm btc-fx" name="focus_activity_type" value="${esc(c.focus_activity_type || '')}" list="btcDl_fat2" placeholder="blank for travel / stay"><datalist id="btcDl_fat2">${(FOCUSX.activity_types || []).map(o => `<option value="${esc(o)}">`).join('')}</datalist></div>
            <div class="col-md-3"><label class="btc-label">Activity head (optional)</label><input class="form-control form-control-sm btc-fx" name="focus_activity_head" value="${esc(c.focus_activity_head || '')}" list="btcDl_fah2" placeholder="All Activity"><datalist id="btcDl_fah2">${(FOCUSX.activity_heads || []).map(o => `<option value="${esc(o)}">`).join('')}</datalist></div>
            <div class="col-md-3"><label class="btc-label">Mode (narration)</label><input class="form-control form-control-sm btc-fx" name="punch[_mode]" value="${esc(P.mode || '')}" maxlength="60"></div>
            <div class="col-md-6"><label class="btc-label">Narration remark (added at the end, optional)</label><input class="form-control form-control-sm btc-fx" name="punch[_narration_remark]" value="${esc(P.narration_remark || '')}" maxlength="200" placeholder="e.g. (TDS Deducted On Advance Payment)"></div>
            <div class="col-12"><div id="btcFocusOut" class="small text-muted">Choose the employee(s) to see the Focus entry…</div></div>`;
    }
    // BTC-FOCUS-02 (24 Nov 2026, testing point 8): 1 validation, 2 values fetched, 3 JV rows, 4 employee JV rows / pending
    function focusHtml(r) {
        const tbl = (cols, rows) => `<div class="table-responsive"><table class="table table-sm table-bordered mb-2" style="font-size:11px"><thead class="table-light"><tr>${cols.map(h => `<th class="text-nowrap">${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.map(rw => `<tr>${rw.map(v => `<td class="text-nowrap">${esc(v)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
        const kv = o => Object.entries(o).map(([k, v]) => `<tr><td class="text-muted text-nowrap">${esc(k)}</td><td>${esc(v)}</td></tr>`).join('');
        const chk = (r.check || []).map(x => `<div class="${x.result === 'Pass' ? 'text-success' : 'text-danger'}"><b>${esc(x.type === 'JV' ? 'Vendor JV' : 'Employee JV')}: ${esc(x.result)}</b>${x.problems ? ' - ' + esc(x.problems) : ''}</div>`).join('');
        const f = r.fetched || [];
        const fcols = f.length ? Object.keys(f[0]) : [];
        const ejvPending = (r.check || []).filter(x => x.type === 'EJV' && x.problems).map(x => x.problems).join('; ');
        return `<div class="border rounded p-2 bg-light-subtle">
            <div class="fw-semibold mb-1">1. Validation</div>${chk || '-'}
            <div class="fw-semibold mt-2 mb-1">2. Fetched from the bill and the masters</div><table class="table table-sm mb-2" style="font-size:12px">${kv(r.bill || {})}</table>
            ${fcols.length ? tbl(fcols, f.map(o => fcols.map(k => o[k] ?? ''))) : ''}
            <div class="fw-semibold mt-2 mb-1">3. JV (vendor bill) - Focus import columns</div>${(r.jv.rows || []).length ? tbl(r.jv.cols, r.jv.rows) : '<div class="text-danger">No JV rows - see the validation above.</div>'}
            <div class="fw-semibold mt-2 mb-1">4. Employee JV (expense booking)</div>${(r.ejv.rows || []).length ? tbl(r.ejv.cols, r.ejv.rows) : `<div class="text-warning-emphasis">${esc(ejvPending || 'Expense booking pending')}</div>`}
            <div class="text-muted mt-1">The vendor JV and the employee JV DocNos are both given at Focus Export on the Punch Screen. A guest's share has no employee JV: it is booked straight to the expense ledger in the vendor JV.</div></div>`;
    }
    // BTC-FORMAT-01 (23 Nov 2026, testing point 7): the bill in its own prescribed format (Hotel / Lodging, Air / Rail /
    // Bus, Hired vehicle, Meals, Team meeting), read-only, on every view of the case
    function billFormat(d) {
        const P = d.punch; if (!P || !Object.values(P.values || {}).some(v => String(v || '').trim() !== '')) return '';
        const cells = Object.entries(P.fields).filter(([k]) => String(P.values[k] || '').trim() !== '').map(([k, l]) => `<div class="col-6 col-md-3 col-lg-2"><div class="btc-label">${esc(l)}</div><div class="small fw-semibold">${esc(P.values[k] || '-')}</div></div>`).join('');
        // BTC-PUNCH-02: the tables of the format (legs, rooms, line items)
        const tbls = Object.entries(P.table_defs || {}).map(([t, td]) => {
            const rows = ((P.tables || {})[t] || []).filter(r => Object.values(r).some(v => String(v || '').trim() !== ''));
            if (!rows.length) return '';
            const cols = Object.keys(td.cols).filter(k => rows.some(r => String(r[k] || '').trim() !== ''));
            return `<div class="col-12"><div class="btc-label">${esc(td.title)}</div><div class="table-responsive"><table class="table table-sm table-bordered mb-1" style="font-size:11px"><tr class="table-light">${cols.map(k => `<th class="text-nowrap">${esc(td.cols[k])}</th>`).join('')}</tr>${rows.map(r => `<tr>${cols.map(k => `<td class="text-nowrap">${esc(r[k])}</td>`).join('')}</tr>`).join('')}</table></div></div>`;
        }).join('');
        return `<div class="border rounded p-2 mb-2"><div class="fw-semibold small mb-1">Bill details - ${esc(P.title)} format${P.saved ? '' : ' <span class="text-muted fw-normal">(as read from the bill, not yet punched)</span>'}</div><div class="row g-2">${cells}${tbls}</div></div>`;
    }
    // BTC-SCAN-01: Finance level verification - each field checked against the hard copy
    // BTC-FORMAT-01: the fields of the bill's own format first, then the Finance data
    function verifyChecks(c, d) {
        const F = d.extract_fields || {}, num = ['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'other_charges', 'bill_amount'];
        const radio = k => `<td class="text-nowrap"><label class="me-2"><input type="radio" name="checks[${esc(k)}]" value="ok"> Matches</label><label class="text-danger"><input type="radio" name="checks[${esc(k)}]" value="diff"> Differs</label></td>`;
        const P = d.punch, own = P ? Object.entries(P.fields).filter(([k]) => String(P.values[k] || '').trim() !== '') : [];
        const ownRows = own.length ? `<tr class="table-light"><th colspan="3">${esc(P.title)} format</th></tr>` + own.map(([k, l]) => `<tr><td class="text-muted">${esc(l)}</td><td>${esc(P.values[k])}</td>${radio('p:' + k)}</tr>`).join('') + `<tr class="table-light"><th colspan="3">Finance data</th></tr>` : '';
        const rows = ownRows + Object.entries(F).map(([k, l]) => `<tr><td class="text-muted">${esc(l)}</td><td>${num.includes(k) ? fmt(c[k]) : esc(k === 'bill_date' ? (c[k] || '').substring(0, 10) : c[k])}</td>
            ${radio(k)}</tr>`).join('');
        return `<div class="col-12"><table class="table table-sm table-bordered small mb-1"><tr class="table-light"><th>Field</th><th>Punched</th><th>Hard copy <button type="button" class="btn btn-link btn-sm p-0 ms-2" onclick="$(this).closest('table').find('input[value=ok]').prop('checked', true)">all match</button></th></tr>${rows}</table>
            <input type="hidden" name="checks_form" value="1"><label class="small"><input type="checkbox" name="hard_copy_seen" value="1"> I have checked the received hard copy of the bill</label></div>`;
    }
    function extractFields(c, d) {
        const F = d.extract_fields || {}, read = (d.extraction && d.extraction.read) || {};
        const num = ['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'other_charges', 'bill_amount'];
        const out = Object.entries(F).map(([k, l]) => {
            const v = k === 'bill_date' ? (c[k] || '').substring(0, 10) : (c[k] ?? '');
            const r = read[k] !== undefined && String(read[k]) !== String(v) ? `<div class="small text-muted">read: ${esc(read[k])}</div>` : '';
            const w = k === 'bill_particulars' ? 'col-md-6' : (k === 'vendor_name' ? 'col-md-4' : 'col-md-2');
            return `<div class="${w}"><label class="btc-label">${esc(l)}</label><input class="form-control form-control-sm" name="${k}" type="${num.includes(k) ? 'number' : (k === 'bill_date' ? 'date' : 'text')}" ${num.includes(k) ? 'step="0.01"' : ''} value="${esc(v)}">${r}</div>`;
        }).join('');
        const dup = (d.duplicates || []).length ? `<div class="col-12 text-danger small">Possible duplicate invoice: ${d.duplicates.map(x => esc(x.case_no + ' (' + x.bill_no + ', ₹' + fmt(x.bill_amount) + ')')).join(', ')}</div>` : '';
        return out + dup + `<div class="col-12"><button type="button" class="btn btn-sm btn-outline-success" id="btcReread"><i class="ri-scan-2-line"></i> Read the invoice again</button> <span class="small text-muted" id="btcRereadMsg">Only empty fields are filled.</span></div>`;
    }
    function actionForm(a, d) {
        const c = d.case, f = [];
        const dl = (k, l, v, opts) => `<div class="col-md-3"><label class="btc-label">${l}</label><input class="form-control form-control-sm" name="dim_${k}" value="${esc(v || '')}" list="btcDl_${k}"><datalist id="btcDl_${k}">${(opts || []).map(o => `<option value="${esc(o)}">`).join('')}</datalist></div>`;
        const inp = (n, l, t = 'text', v = '') => `<div class="col-md-3"><label class="btc-label">${l}</label><input class="form-control form-control-sm" type="${t}" name="${n}" value="${esc(v)}"></div>`;
        const rmk = (req) => `<div class="col-md-6"><label class="btc-label">Remark${req ? ' (required)' : ''}</label><input class="form-control form-control-sm" name="remark"></div>`;
        const file = (k, l) => `<div class="col-md-4"><label class="btc-label">${l}</label><input type="hidden" name="file_kinds[]" value="${k}"><input type="file" class="form-control form-control-sm" name="files[]" accept=".pdf,.jpg,.jpeg,.png"></div>`;
        // BTC-READER-01 (18 Nov 2026): read the chosen (or attached) invoice and fill the bill fields
        const readInv = () => READER ? `<div class="col-12"><button type="button" class="btn btn-sm btn-outline-success btc-read-inv"><i class="ri-scan-2-line"></i> Read invoice and fill the fields</button> <span class="small text-muted btc-read-msg">Choose the bill file first, or it reads the bill already attached.</span></div>` : '';
        const today = () => new Date().toISOString().substring(0, 10);
        switch (a) {
            case 'submit':
                // BTC-MGR-RET-01 (1 Dec 2026, testing point 60): returned by the manager - correct the request details here
                if (d.correction) {
                    const dt = v => (v || '').substring(0, 10);
                    f.push(`<div class="col-12 small text-danger">Returned for correction by ${esc(d.correction.by || 'the manager')}: <b>${esc(d.correction.remark)}</b>. Correct the details and submit again.</div>`,
                        `<div class="col-md-6"><label class="btc-label">Purpose</label><input class="form-control form-control-sm" name="purpose" maxlength="500" value="${esc(c.purpose)}"></div>`);
                    if (c.travel_from || c.travel_to || c.travel_date) f.push(inp('travel_from', 'Travel from', 'text', c.travel_from || ''), inp('travel_to', 'Travel to', 'text', c.travel_to || ''), inp('travel_date', 'Travel date', 'date', dt(c.travel_date)), ...(c.trip_type === 'round_trip' ? [inp('return_date', 'Return date', 'date', dt(c.return_date))] : []));
                    else f.push(inp('location', 'Location', 'text', c.location || ''), inp('service_from', c.category === 'hotel' ? 'Stay from' : 'Date from', 'date', dt(c.service_from)), inp('service_to', c.category === 'hotel' ? 'Stay to' : 'Date to', 'date', dt(c.service_to)));
                    if (c.route !== 'admin_booking') f.push(inp('estimated_amount', 'Estimated amount ₹', 'number', c.estimated_amount ?? ''));
                    if (!c.passengers_json) f.push(inp('pax_count', 'No. of persons', 'number', c.pax_count || ''), `<div class="col-md-6"><label class="btc-label">Guests (comma-separated)</label><input class="form-control form-control-sm" name="guests" maxlength="500" value="${esc(c.guests || '')}"></div>`);
                    f.push(`<div class="col-md-6"><label class="btc-label">Remarks</label><input class="form-control form-control-sm" name="request_remarks" maxlength="500" value="${esc(c.request_remarks || '')}"></div>`);
                }
                // BTC-REQ-13 (17 Nov 2026): attach the quotation from the case itself
                if (c.route === 'employee_advance') f.push(inp('quotation_amount', 'Quotation amount ₹', 'number', c.quotation_amount), inp('advance_amount', 'Advance required ₹', 'number', c.advance_amount), file('quotation', 'Quotation' + ((d.files || []).some(x => x.kind === 'quotation') ? ' (one attached; add another)' : '')));
                else f.push(file('supporting', 'Attach a file (optional)'));
                f.push(rmk(false)); break;
            case 'manager_return': f.push(`<div class="col-12 small">The request goes back to the requester as a draft to correct and submit again.</div>`, rmk(true)); break;   // BTC-MGR-RET-01
            case 'manager_approve': if (c.route === 'employee_advance' && Number(c.advance_amount) > 0) f.push(inp('advance_approved', 'Advance approved ₹ (requested ₹' + fmt(c.advance_amount) + ')', 'number', c.advance_amount));
                // BTC-TRIP-01 (25 Nov 2026, testing points 20 / 21): the manager decides the booking type of an Air / Train booking
                if (c.route === 'admin_booking' && BOOKING_TYPE_CATS.includes(c.category)) f.push(`<div class="col-md-4"><label class="btc-label">Booking type <span class="text-danger">*</span></label><select class="form-select form-select-sm" name="booking_type" required><option value="">— choose —</option>${Object.entries(BOOKING_TYPES).map(([k, l]) => `<option value="${k}" ${c.booking_type === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></div>`);
                f.push(rmk(false)); break;
            case 'change_vendor': f.push(vendorPick(c), rmk(true)); break;   // BTC-REQ-19
            // point 106 (15 Dec 2026): Level 2 admin reviews the booking made by Level 1
            case 'booking_l2_approve': f.push(`<div class="col-12 small">Booked by Level 1: ${esc(c.vendor_name || '')}${c.booking_ref ? ', ref ' + esc(c.booking_ref) : ''}, ₹${fmt(c.booking_amount)}${Number(c.advance_amount) > 0 && !(Number(c.advance_paid_amount) > 0) ? ', advance ₹' + fmt(c.advance_amount) + ' (goes to Finance after approval)' : ''}${c.vendor_contact_name || c.vendor_contact_mobile ? '. Contact: ' + esc([c.vendor_contact_name, c.vendor_contact_mobile, c.vendor_contact_email].filter(Boolean).join(', ')) : ''}.</div>`, rmk(false)); break;
            case 'booking_l2_return': f.push(`<div class="col-12 small">The booking goes back to Level 1 to correct and confirm again.</div>`, rmk(true)); break;
            case 'confirm_booking': case 'modify_booking': f.push(vendorPick(c),
                // point 104 (15 Dec 2026): vendor contact - filled from the hotel master when the vendor is chosen, editable
                inp('vendor_contact_name', 'Vendor contact person', 'text', c.vendor_contact_name), inp('vendor_contact_mobile', 'Vendor mobile number', 'text', c.vendor_contact_mobile), inp('vendor_contact_email', 'Vendor e-mail ID', 'email', c.vendor_contact_email),
                // BTC-BUS-01: the class booked (above the class asked for only once the manager approved it)
                ...(c.travel_class ? [`<div class="col-md-4"><label class="btc-label">Class booked <span class="text-danger">*</span></label><select class="form-select form-select-sm" name="booked_class" required>${Object.keys(BUS_CLASSES).filter(k => BUS_CLASSES[k] <= Math.max(BUS_CLASSES[c.travel_class] || 0, c.class_approval === 'approved' ? (BUS_CLASSES[c.proposed_class] || 0) : 0)).map(k => `<option ${k === (c.booked_class || (c.class_approval === 'approved' ? c.proposed_class : c.travel_class)) ? 'selected' : ''}>${k}</option>`).join('')}</select></div>`] : []),
                // BTC-VEH-01 (testing point 36): the vehicle booked (another type only with the reason), vehicle and driver
                ...(VEH_CATS.includes(c.category) ? [`<div class="col-md-4"><label class="btc-label">Vehicle type booked <span class="text-danger">*</span> (asked: ${esc(c.vehicle_type || '-')})</label><select class="form-select form-select-sm" name="booked_vehicle_type" required>${VEH_TYPES.map(k => `<option ${k === (c.booked_vehicle_type || c.vehicle_type) ? 'selected' : ''}>${k}</option>`).join('')}</select></div>`,
                    inp('alt_vehicle_reason', 'Reason for another vehicle type (if the type asked is not available)', 'text', c.alt_vehicle_reason),
                    inp('vehicle_no', 'Vehicle number *', 'text', c.vehicle_no), inp('driver_name', 'Driver name *', 'text', c.driver_name), inp('driver_phone', 'Driver contact number *', 'text', c.driver_phone)] : []),
                inp('booking_ref', c.category === 'hotel' ? 'Booking reference (optional)' : 'Booking reference / confirmation', 'text', c.booking_ref), inp('booking_amount', 'Booking amount ₹ (0 allowed)', 'number', c.booking_amount ?? (c.estimated_amount || c.quotation_amount || 0)),
                ...(Number(c.advance_paid_amount) > 0 ? [] : [inp('advance_amount', 'Advance to vendor ₹ (0 = none)', 'number', c.advance_amount || 0)]),   // BTC-REQ-27 inp('booking_date', 'Booking date', 'date', (c.booking_date || '').substring(0, 10)),
                // BTC-HOTEL-37 / BTC-RET-01 (testing points 37-39): Stay from / to for a hotel; no activity dates for a journey
                ...(TRIP_CATS.includes(c.category) ? [] : [inp('service_from', c.category === 'hotel' ? 'Stay from' : 'Activity from', 'date', (c.service_from || '').substring(0, 10)), inp('service_to', c.category === 'hotel' ? 'Stay to' : 'Activity to', 'date', (c.service_to || '').substring(0, 10))]),
                ...(['air', 'train'].includes(c.category) ? [inp('pnr', c.trip_type === 'round_trip' ? 'PNR (onward)' : 'PNR', 'text', c.pnr), inp('travel_sector', c.trip_type === 'round_trip' ? 'Sector (onward)' : 'Sector', 'text', c.travel_sector), inp('travel_date', c.trip_type === 'round_trip' ? 'Travel date (onward)' : 'Travel date', 'date', (c.travel_date || '').substring(0, 10))] : []),
                ...(['air', 'train'].includes(c.category) && c.trip_type === 'round_trip' ? [`<div class="col-12 small fw-semibold mt-1">Return journey</div>`, inp('return_pnr', 'PNR (return)', 'text', c.return_pnr),
                    inp('return_sector', 'Sector (return)', 'text', c.return_sector || ((c.travel_to || '') + ' - ' + (c.travel_from || ''))), inp('return_date', 'Return travel date', 'date', (c.return_date || '').substring(0, 10)),
                    inp('return_booking_ref', 'Return booking reference (if booked separately)', 'text', c.return_booking_ref)] : []),
                file('supporting', 'Booking confirmation'), rmk(a === 'modify_booking')); break;
            case 'cancel_booking': f.push(rmk(true)); break;
            // BTC-BUS-01 (26 Nov 2026, testing point 27): no seat in the class asked for -> a higher class with the reason,
            // approved by the reporting manager before booking
            case 'propose_class': f.push(`<div class="col-12 small">Seat not available in <b>${esc(c.travel_class || '')}</b>. Propose the higher class; the reporting manager must approve it before it is booked.</div>`,
                `<div class="col-md-4"><label class="btc-label">Proposed class <span class="text-danger">*</span></label><select class="form-select form-select-sm" name="proposed_class" required>${Object.keys(BUS_CLASSES).filter(k => BUS_CLASSES[k] > (BUS_CLASSES[c.travel_class] || 0)).map(k => `<option>${k}</option>`).join('')}</select></div>`, rmk(true)); break;
            case 'class_approve': case 'class_reject': f.push(`<div class="col-12 small">Asked for <b>${esc(c.travel_class || '')}</b>; Admin proposes <b>${esc(c.proposed_class || '')}</b> - ${esc(c.class_reason || '')}</div>`, rmk(a === 'class_reject')); break;
            case 'forward_to_dms': f.push(inp('bill_forwarded_dms_on', 'Physical bill handed over to DMS on', 'date', today()), inp('bill_no', 'Bill no. (if known)', 'text', c.bill_no), inp('bill_amount', 'Bill total ₹ (if known)', 'number', c.bill_amount), rmk(false)); break;   // BTC-V2
            case 'complete_activity': f.push(inp('activity_completed_on', 'Activity completed on', 'date'), rmk(false)); break;
            case 'record_refund': f.push(inp('advance_refund', 'Refund received ₹ (balance ₹' + fmt(d.advance.balance) + ')', 'number'), inp('advance_refund_on', 'Received on', 'date'), rmk(false)); break;
            case 'manager_reject': case 'cancel': f.push(rmk(true)); break;
            case 'advance_paid': f.push(inp('advance_paid_amount', 'Actual advance paid ₹ (approved ₹' + fmt(c.advance_approved ?? c.advance_amount) + ')', 'number', c.advance_approved ?? c.advance_amount), inp('advance_payment_ref', 'Payment reference / UTR'), inp('advance_paid_on', 'Advance paid on', 'date'), inp('advance_activity_id', 'Xeasy Advance ID (if raised there)', 'number'), inp('tds_on_advance', 'TDS deducted on advance ₹', 'number', 0)); break;
            case 'booked': f.push(rmk(false)); break;
            case 'submit_bill': f.push(`<div class="col-12 small text-muted">Upload the bill (PDF or photo). Xeasy reads it and sends it to Finance.</div>`, file('bill', 'Final bill'), file('supporting', 'Supporting'));   // BTC-V2: the data is read from the bill
                if (c.category === 'air') f.push(inp('pnr', 'PNR', 'text', c.pnr), inp('travel_sector', 'Sector', 'text', c.travel_sector), inp('travel_date', 'Travel date', 'date', (c.travel_date || '').substring(0, 10)), file('boarding_pass', 'Boarding pass (if available)')); break;
            case 'focus_entry': {   // BTC-V2: the Focus entry on the Verifier 1 screen
                // BTC-FOCUS-02 (24 Nov 2026, testing point 8): the form of the tracker - the only inputs are the employees,
                // Type of expense, Type of activity and Activity head; everything else is fetched from the bill and the masters
                // and shown as the Focus entry itself (validation, fetched values, JV rows, employee JV rows or why it waits)
                const dup = (d.duplicates || []).length ? `<div class="col-12 text-danger small">Possible duplicate: ${d.duplicates.map(x => esc(x.case_no + ' (' + x.bill_no + ', ₹' + fmt(x.bill_amount) + ')')).join(', ')} <label class="ms-2"><input type="checkbox" name="duplicate_override" value="1"> not a duplicate</label></div>` : '';
                const paxCodes = Object.keys(d.focus_pax || {}).join(', ');
                f.push(`<div class="col-12 fw-semibold small">Focus entry - inputs</div>`,
                    `<div class="col-md-4"><label class="btc-label">Employee code(s) on the bill (one or more pax)</label><input class="form-control form-control-sm btc-fx" name="pax_codes" value="${esc(paxCodes)}" placeholder="e.g. 897, 1363"></div>`,
                    `<div class="col-md-3"><label class="btc-label">Type of expense</label><select class="form-select form-select-sm btc-fx" name="focus_expense_type">${(FOCUSX.expense_types || []).map(t => `<option ${t === (c.focus_expense_type || (FOCUSX.expense_type_by_category || {})[c.category]) ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></div>`,
                    `<div class="col-md-3"><label class="btc-label">Type of activity (meeting / market / training)</label><input class="form-control form-control-sm btc-fx" name="focus_activity_type" value="${esc(c.focus_activity_type || '')}" list="btcDl_fat" placeholder="blank for travel / stay"><datalist id="btcDl_fat">${(FOCUSX.activity_types || []).map(o => `<option value="${esc(o)}">`).join('')}</datalist></div>`,
                    `<div class="col-md-2"><label class="btc-label">Activity head (optional)</label><input class="form-control form-control-sm btc-fx" name="focus_activity_head" value="${esc(c.focus_activity_head || '')}" list="btcDl_fah" placeholder="All Activity"><datalist id="btcDl_fah">${(FOCUSX.activity_heads || []).map(o => `<option value="${esc(o)}">`).join('')}</datalist></div>`,
                    dup,
                    (d.claim_overlaps || []).length ? `<div class="col-12 text-danger small">Also in the employee's own expense claim: ${d.claim_overlaps.map(o => esc(o.type + ' ' + o.date + ' ₹' + fmt(o.amount) + ' (' + o.status + ', ExpId ' + o.exp_id + ')')).join('; ')} <label class="ms-2"><input type="checkbox" name="claim_overlap_override" value="1"> not the same expense</label></div>` : '',
                    d.gstin_ok === false ? `<div class="col-12 text-danger small">Vendor GSTIN ${esc(c.vendor_gstin)} is not a valid GSTIN (format / check digit) - check before claiming GST input.</div>` : '',
                    `<div class="col-12"><div id="btcFocusOut" class="small text-muted">Working out the Focus entry…</div></div>`,
                    // payment side (net payable), not part of the JV: TDS and advance set-off, as before
                    `<div class="col-12"><details><summary class="small">Payment details: TDS ${fmt(c.tds_amount || 0)} · advance set-off - change only if needed</summary><div class="row g-2 mt-1">
                        <div class="col-md-5"><label class="btc-label">Nature of payment (decides TDS)</label><select class="form-select form-select-sm" name="tds_nature" onchange="(function(s){const n=NATURES[s.value]; const r=s.form.querySelector('[name=tds_rate]'); if(n&&r){ const pan=(${JSON.stringify(c.vendor_gstin || '')}).toUpperCase(); const ind=pan.length===15&&['P','H'].includes(pan[5]); r.value=n.rate[ind?0:1]; }})(this)">${Object.entries(NATURES).map(([k, n]) => `<option value="${k}" ${k === (c.tds_nature || NATURE_BY_CAT[c.category] || 'none') ? 'selected' : ''}>${n.label}</option>`).join('')}</select></div>
                        ${inp('tds_rate', 'TDS rate %', 'number', c.tds_rate || 0)}${inp('advance_adjusted', 'Advance to set off ₹ (paid ₹' + fmt(c.advance_amount) + ')', 'number', c.advance_amount || 0)}
                        ${d.vendor_year ? `<div class="col-12 small text-muted">This vendor in FY ${esc(d.vendor_year.fy)}: ₹${fmt(d.vendor_year.total)} in ${d.vendor_year.count} bill(s). <label class="ms-2"><input type="checkbox" name="tds_threshold_override" value="1"> TDS not applicable (give remark)</label></div>` : ''}
                        <div class="col-md-4"><label class="btc-label">TDS base ₹ (amount before GST)</label><input class="form-control form-control-sm" type="number" step="0.01" name="taxable_amount" value="${esc(c.taxable_amount || c.bill_amount)}">
                            <div class="small ${c.taxable_amount ? 'text-muted' : 'text-warning'}">${c.taxable_amount ? 'From the invoice (taxable amount)' : 'No taxable amount on the invoice - the full bill is taken; enter the amount before GST if GST is shown separately'}</div></div>
                        <div class="col-md-8"><label class="btc-label">Reason, if the TDS rate is not the rate of the nature of payment</label><input class="form-control form-control-sm" name="tds_override_reason" maxlength="500" value="${esc(c.tds_override_reason || '')}"></div>
                        <div class="col-12"><div class="btc-tds-sum small border rounded p-2 bg-light"></div></div></div></details></div>`,
                    rmk(false));
                break;
            }
            case 'pay': {
                // BTC-PAY-01 (17 Nov 2026): mode, UTR, bank reference; a part payment leaves the rest due
                const due = Math.round((Number(c.net_payable || 0) - Number(c.paid_amount || 0)) * 100) / 100;
                f.push(inp('paid_amount', 'Amount paid now ₹ (due ₹' + fmt(due) + (Number(c.paid_amount) > 0 ? ', already paid ₹' + fmt(c.paid_amount) : '') + ')', 'number', due),
                    inp('paid_on', 'Paid on', 'date', new Date().toISOString().substring(0, 10)),
                    `<div class="col-md-3"><label class="btc-label">Mode</label><select class="form-select form-select-sm" name="payment_mode"><option value="">Choose</option>${Object.entries(d.payment_modes || {}).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select></div>`,
                    inp('utr_number', 'UTR / cheque no.'), inp('payment_bank_ref', 'Bank reference (optional)'), file('payment_proof', 'Payment advice'), rmk(false));
                break;
            }
            case 'payment_failed': f.push(`<div class="col-md-6"><label class="btc-label">Payment that failed / came back</label><select class="form-select form-select-sm" name="payment_id">${(d.payments || []).filter(p => p.status === 'success').map(p => `<option value="${p.id}">₹${fmt(p.amount)} · ${esc(p.on || '')} · ${esc(p.mode || '')} · UTR ${esc(p.utr || '')}</option>`).join('')}</select></div>`, rmk(true)); break;
            case 'waive_document': f.push(`<div class="col-md-6"><label class="btc-label">Waive (cannot be obtained)</label><div>${d.pending.map(p => { const k = p.startsWith('original') ? 'original' : 'boarding_pass'; return `<label class="me-3"><input type="checkbox" name="waive[]" value="${k}"> ${esc(p)}</label>`; }).join('')}</div></div>`, rmk(true)); break;
            case 'verify1_return': f.push(verifyChecks(c, d), `<div class="col-12 small text-muted">Mark the fields that differ; they are given as the reason if no remark is typed.</div>`, rmk(false)); break;
            case 'hold': case 'release_hold': case 'verify1_reject': case 'fin_reject': f.push(rmk(true)); break;
            case 'close': f.push(rmk(false)); break;
            case 'return': f.push(`<div class="col-12 small text-muted">Back to the requester to upload a correct bill.</div>`, rmk(true)); break;
            // BTC-V2 (19 Nov 2026): the revised steps
            case 'dms_receive': f.push(inp('dms_received_on', 'Physical bill received by DMS on', 'date', today()), inp('dms_to_finance_on', 'Handed over to Finance on', 'date', today()), inp('dms_doc_no', 'DMS entry no. (optional)', 'text', c.dms_doc_no), rmk(false)); break;
            case 'finance_upload': f.push(`<div class="col-md-3"><label class="btc-label">Bill received from</label><select class="form-select form-select-sm" name="bill_source">${Object.entries(d.bill_sources || {}).filter(([k]) => k !== 'employee').map(([k, l]) => `<option value="${k}" ${k === (c.bill_source && c.bill_source !== 'employee' ? c.bill_source : (c.route === 'admin_booking' ? 'dms' : 'vendor')) ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></div>`, file('bill', 'Scanned invoice'), file('supporting', 'Supporting'), file('supporting', 'Supporting'), rmk(false)); break;
            case 'save_extraction': f.push(punchForm(c, d), extractFields(c, d), rmk(false)); break;
            case 'confirm_extraction': if (WS_MODE) { f.push(wsPanes(c, d)); break; }   // point 96 part B: the workspace tabs
                f.push(punchForm(c, d), extractFields(c, d), punchFocusInputs(c, d), rmk(false)); break;   // BTC-FLOW-18
            // BTC-SCAN-01: Finance Advance Approval and the scanned bill not to be processed
            case 'adv_fin_approve': f.push(`<div class="col-12 small">Advance ₹${fmt(c.advance_approved ?? c.advance_amount)} to ${esc(c.vendor_name || c.emp_name || '')}${c.quotation_amount ? ' (quotation ₹' + fmt(c.quotation_amount) + ')' : ''}.</div>`, rmk(false)); break;
            case 'adv_instruct': f.push(inp('adv_instruction_ref', 'Payment instruction ref. (optional)'), rmk(false)); break;
            case 'adv_fin_reject': case 'discard_scan': f.push(rmk(true)); break;
            case 'verify1': {
                const dup = (d.duplicates || []).length ? `<div class="col-12 text-danger small">Possible duplicate: ${d.duplicates.map(x => esc(x.case_no + ' (' + x.bill_no + ', ₹' + fmt(x.bill_amount) + ')')).join(', ')} <label class="ms-2"><input type="checkbox" name="duplicate_override" value="1"> not a duplicate</label></div>` : '';
                const ov = (d.claim_overlaps || []).length ? `<div class="col-12 text-danger small">Also in the employee's own expense claim: ${d.claim_overlaps.map(o => esc(o.type + ' ' + o.date + ' ₹' + fmt(o.amount) + ' (' + o.status + ', ExpId ' + o.exp_id + ')')).join('; ')} <label class="ms-2"><input type="checkbox" name="claim_overlap_override" value="1"> not the same expense</label></div>` : '';
                f.push(`<div class="col-12 small">Check every field with the received hard copy of the bill (and the scan on the left). Verify when all match; if a field differs, return it for correction.</div>`, verifyChecks(c, d), dup, ov,
                    c.focus_jv_doc ? `<div class="col-12"><div class="fw-semibold small">Focus entry made on the Punch Screen (JV ${esc(c.focus_jv_doc)})</div><div id="btcFocusOut" class="small text-muted">Loading…</div></div>` : '', rmk(false));
                break;
            }
            case 'pay_instruct': f.push(inp('pay_instruction_ref', 'Payment instruction ref. (optional)'), rmk(false)); break;   // BTC-PAY-02
            case 'fin_approve': f.push(`<div class="col-12 small">Net payable ₹${fmt(c.net_payable)}${c.jv_no ? ' · JV ' + esc(c.jv_no) : ''}${c.focus_exported_at ? ' · Focus export ' + esc(c.focus_exported_at.substring(0, 10)) : ' · <span class="text-danger">Focus entry not exported yet</span>'}</div>`, rmk(false)); break;
            case 'fin_return': f.push(`<div class="col-md-4"><label class="btc-label">Return to</label><select class="form-select form-select-sm" name="return_to"><option value="finance_verified">Verifier 1 (Focus entry)</option><option value="bill_submitted">Data extraction (invoice data)</option></select></div>`, rmk(true)); break;
            case 'receive_document': f.push(`<div class="col-md-3"><label class="btc-label">Document</label><select class="form-select form-select-sm" name="document"><option value="original">Original bill</option><option value="boarding_pass">Boarding pass</option></select></div>`, inp('received_on', 'Received on', 'date'), file('original', 'Scan (optional)')); break;
        }
        return f.join('');
    }
    const LABEL = {booking_l2_approve: 'Approve booking (Level 2)', booking_l2_return: 'Return to Level 1', pay_instruct: 'Give payment instruction', change_vendor: 'Update vendor', forward_to_dms: 'Physical bill handed to DMS', dms_receive: 'Received by DMS, handed to Finance', confirm_booking: 'Confirm booking', propose_class: 'Propose higher class', class_approve: 'Approve higher class', class_reject: 'Do not approve higher class', modify_booking: 'Change booking', cancel_booking: 'Cancel booking', complete_activity: 'Activity completed', record_refund: 'Record refund', submit: 'Submit', manager_approve: 'Approve', manager_reject: 'Reject', manager_return: 'Return for correction', advance_paid: 'Advance paid', booked: 'Mark booked', submit_bill: 'Upload bill', finance_upload: 'Upload scanned bill', save_extraction: 'Save punch', confirm_extraction: 'Focus Export (save punch, send to Finance verification)', verify1: 'Verified', adv_fin_approve: 'Approve advance', adv_fin_reject: 'Reject advance', adv_instruct: 'Instruct payment', discard_scan: 'Not a BTC bill / scanned twice', verify1_return: 'Return for correction', verify1_reject: 'Reject', focus_entry: 'Save Focus entry, send for approval', fin_approve: 'Approve', fin_return: 'Return', fin_reject: 'Reject', pay: 'Record payment', close: 'Close', payment_failed: 'Payment failed / returned', waive_document: 'Waive document', hold: 'Put on hold', release_hold: 'Release hold', return: 'Return to requester', receive_document: 'Document received', cancel: 'Cancel case'};

    // BTC-V2: the extracted invoice data in the Finance data format (with what the reader found)
    function extractTable(c, d) {
        const F = d.extract_fields || {}, x = d.extraction || {};
        if (!x.status && !c.bill_no) return '';
        const st = {read: 'Read', partial: 'Partly read', failed: 'Not read', corrected: 'Corrected by Finance', pending: 'Being read'}[x.status] || '';
        const cells = Object.entries(F).map(([k, l]) => `<tr><td class="text-muted">${esc(l)}</td><td>${['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'other_charges', 'bill_amount'].includes(k) ? fmt(c[k]) : esc(k === 'bill_date' ? (c[k] || '').substring(0, 10) : c[k])}</td></tr>`).join('');
        const P = d.punch, pv = P && P.saved ? Object.entries(P.fields).filter(([k]) => (P.values[k] || '') !== '') : [];
        const punched = pv.length ? `<p class="btc-label">Punched (${esc(P.title)})</p><table class="table table-sm table-bordered small mb-2"><tr>${pv.map(([k, l]) => `<td><span class="text-muted">${esc(l)}</span><br>${esc(P.values[k])}</td>`).join('')}</tr></table>` : '';
        return punched + `<div class="mb-2"><p class="btc-label">Extracted invoice data ${st ? '<span class="badge bg-light text-dark">' + st + '</span>' : ''} ${x.note ? '<span class="text-muted small">' + esc(x.note) + '</span>' : ''}</p>
            <table class="table table-sm table-bordered small mb-1">${cells}</table>${(x.missing || []).length ? '<div class="text-danger small">Required, still empty: ' + esc(x.missing.join(', ')) + '</div>' : ''}${x.breakup ? '<div class="text-danger small">' + esc(x.breakup) + '</div>' : ''}</div>`;
    }
    // ============================================================================================================
    // Point 96 part B (15 Dec 2026, Sheet12 sections 3-14): the BTC Punch Screen as a split-screen workspace -
    // invoice viewer on the left (40%), four tabs on the right (Invoice Punching, Accounting Details, Request Details,
    // History), a compact header and a fixed bottom action bar. Only the layout changes: the same punch form, Focus
    // entry, actions and checks as before (Save punch = save_extraction, Focus Export = confirm_extraction).
    // ============================================================================================================
    // point 96 sections 27 and 29 (15 Dec 2026): the TDS worked out as Finance fills the payment details (nothing saved)
    function tdsSum($f, c) {
        const n = NATURES[$f.find('[name=tds_nature]').val()] || {}, rate = Number($f.find('[name=tds_rate]').val() || 0), base = Number($f.find('[name=taxable_amount]').val() || 0);
        const pan = String(c.vendor_gstin || '').toUpperCase(), ind = pan.length === 15 && ['P', 'H'].includes(pan[5]);
        const natRate = n.rate ? Number(n.rate[ind ? 0 : 1]) : 0, total = Math.round(base * rate / 100), adv = Number(c.tds_on_advance || 0), bal = Math.max(0, total - adv);
        const row = (l, v, b) => `<div class="d-flex justify-content-between ${b ? 'fw-semibold border-top mt-1 pt-1' : ''}"><span class="text-muted">${l}</span><span>${v}</span></div>`;
        $f.find('.btc-tds-sum').html(`<div style="max-width:460px">${row('Gross invoice amount', '₹' + fmt(c.bill_amount || 0))}${row('TDS base', '₹' + fmt(base))}${row('Section', esc(n.section || 'none'))}${row('Rate', rate + '%' + (rate !== natRate && n.section && n.section !== 'none' ? ' <span class="text-warning">(nature rate ' + natRate + '% - give the reason)</span>' : ''))}
            ${row('Total applicable TDS', '₹' + fmt(total))}${row('TDS already deducted on the advance', '₹' + fmt(adv))}${row('Balance TDS to deduct now', '₹' + fmt(bal), true)}
            ${adv > total + 0.5 ? '<div class="text-danger mt-1">TDS on the advance is more than the TDS on the bill - Finance review (excess TDS); nothing more is deducted.</div>' : ''}
            <div class="text-muted mt-1">TDS reduces the vendor payment, not the expense.</div></div>`);
    }
    $(document).on('input change', '#btcActForm [name=tds_nature], #btcActForm [name=tds_rate], #btcActForm [name=taxable_amount]', function () {
        const $f = $(this).closest('form'); if ($f.find('.btc-tds-sum').length && $f.data('tdsCase')) tdsSum($f, $f.data('tdsCase'));
    });
    let WS_MODE = false, WS_ENT = 'VNR', WS_LEDOPT = {}, WS_ALLOC = {};
    // point 96 section 20: the Focus ledger / sub-ledger pairs as options (value "ledger||sub")
    function wsLedOpts(ent, l, s, first) {
        const list = WS_LEDOPT[ent] || [], cur = (l || '') + '||' + (s || 'N/A');
        let has = false;
        const o = list.map(x => { const v = x.l + '||' + x.s; const sel = l && v.toUpperCase() === cur.toUpperCase(); has = has || sel;
            return `<option value="${esc(v)}" ${sel ? 'selected' : ''}>${esc((x.ln || x.l) + ' (' + x.l + ') - ' + (x.sn || x.s) + (x.s !== 'N/A' ? ' (' + x.s + ')' : ''))}</option>`; }).join('');
        return `<option value="">${esc(first)}</option>` + (l && !has ? `<option value="${esc(cur)}" selected>${esc(l + ' / ' + (s || 'N/A'))} (not in the ${ent} list)</option>` : '') + o;
    }
    function wsLedRows(rows) {
        if (!rows.length) return '<span class="text-muted">No allocation yet.</span>';
        const src = {row: 'Finance (row)', bill: 'Finance (bill)', suggested: 'Suggested - confirm'};
        return `<div class="d-flex gap-2 align-items-center mb-2"><select class="form-select form-select-sm" id="wsBulkPick" style="max-width:60%">${wsLedOpts(rows[0].entity, '', '', '- ledger for the ticked rows -')}</select>
                <button type="button" class="btn btn-sm btn-outline-primary" id="wsBulkDo">Apply to ticked rows</button><button type="button" class="btn btn-sm btn-link" id="wsBulkClear">Ticked rows: same as the bill</button></div>
            <table class="table table-sm table-bordered mb-0"><thead class="table-light"><tr><th><input type="checkbox" id="wsAllTick"></th><th>Who</th><th>Bill line</th><th class="text-end">Amount ₹</th><th>Dr account (vendor JV)</th><th>Expense ledger / sub ledger</th></tr></thead><tbody>
            ${rows.map(r => `<tr data-key="${r.key}" data-ent="${r.entity}"><td><input type="checkbox" class="wsTick"></td><td>${esc((r.code ? r.code + ' - ' : '') + r.name)}<div class="text-muted">${r.kind === 'guest' ? 'Guest' : 'Employee'} · ${r.entity}</div></td><td>${esc(r.line)}<div class="text-muted">${esc(r.type)}</div></td><td class="text-end">${fmt(r.amount)}</td>
                <td>${r.kind === 'employee' ? esc(r.account || '') : 'Direct expense (ledger)'}</td>
                <td><select class="form-select form-select-sm wsRowPick">${wsLedOpts(r.entity, (WS_ALLOC[r.key] || {}).l, (WS_ALLOC[r.key] || {}).s, 'Same as the bill')}</select>
                <div class="${r.error ? 'text-danger' : 'text-muted'}">${r.error ? esc(r.error) : esc((r.ledger || '-') + ' / ' + (r.sub || 'N/A') + ' · ' + (src[r.source] || r.source))}</div></td></tr>`).join('')}</tbody></table>`;
    }
    function wsAllocSave() { $('#wsAllocH').val(JSON.stringify(WS_ALLOC)).trigger('change'); $('#wsLedL').trigger('change'); }
    const WS_TAX = ['vendor_gstin', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'other_charges', 'hsn_sac', 'gst_rate'];
    const wsCard = (letter, title, inner, id) => `<div class="btc-ws-card" ${id ? 'id="' + id + '"' : ''}><div class="btc-ws-card-h"><span class="btc-ws-letter">${letter}</span>${esc(title)}</div>${inner}</div>`;
    function wsInvoiceFields(c, d) {
        const F = d.extract_fields || {}, read = (d.extraction && d.extraction.read) || {};
        const num = ['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'other_charges', 'bill_amount'];
        const one = ([k, l]) => {
            const v = k === 'bill_date' ? (c[k] || '').substring(0, 10) : (c[k] ?? '');
            const r = read[k] !== undefined && String(read[k]) !== String(v) ? `<div class="small text-muted">read: ${esc(read[k])}</div>` : '';
            const w = k === 'bill_particulars' ? 'col-12' : (k === 'vendor_name' ? 'col-md-6' : 'col-md-3');
            return `<div class="${w}"><label class="btc-label">${esc(l)}</label><input class="form-control form-control-sm" name="${k}" type="${num.includes(k) ? 'number' : (k === 'bill_date' ? 'date' : 'text')}" ${num.includes(k) ? 'step="0.01"' : ''} value="${esc(v)}">${r}</div>`;
        };
        const ent = Object.entries(F), main = ent.filter(([k]) => !WS_TAX.includes(k)), tax = ent.filter(([k]) => WS_TAX.includes(k));
        return `<div class="row g-2">${main.map(one).join('')}</div>`
            + (tax.length ? `<details class="mt-2"><summary class="small text-muted">Tax breakup (kept for records and TDS; not needed to punch a BTC bill)</summary><div class="row g-2 mt-1">${tax.map(one).join('')}</div></details>` : '')
            + `<div class="mt-2"><button type="button" class="btn btn-sm btn-outline-success" id="btcReread"><i class="ri-scan-2-line"></i> Read the invoice again</button> <span class="small text-muted" id="btcRereadMsg">Only empty fields are filled.</span></div>`;
    }
    function wsSummaryA(c, d) {
        const x = d.extraction || {}, st = {read: ['Read', 'ok'], partial: ['Partly read', 'warn'], failed: ['Not read', 'bad'], corrected: ['Corrected by Finance', 'ok'], pending: ['Being read', 'warn']}[x.status] || ['Not read yet', 'warn'];
        const rec = (d.logs || []).find(l => l.action === 'confirm_receipt');
        const pend = (d.pending || []).filter(p => /original/i.test(p));
        const receipt = rec ? ['Received by Finance ' + rec.at, 'ok'] : (pend.length ? ['Original bill pending', 'warn'] : ['Original bill with Finance', 'ok']);
        const it = (l, v) => `<div class="btc-ws-kv"><div class="btc-label">${esc(l)}</div><div class="btc-val">${v || '<span class="text-muted">-</span>'}</div></div>`;
        return `<div class="d-flex flex-wrap gap-3 align-items-start">
            <div class="btc-ws-amount"><div class="btc-label">Invoice amount (inclusive of taxes)</div><div class="btc-ws-amount-v">₹${fmt(c.bill_amount || 0)}</div></div>
            ${it('Vendor', esc(c.vendor_name || '') + (c.vendor_code ? ' <span class="text-muted">(' + esc(c.vendor_code) + ')</span>' : ' <span class="text-muted">(no vendor code)</span>'))}
            ${it('Invoice no.', esc(c.bill_no || ''))}${it('Invoice date', esc((c.bill_date || '').substring(0, 10)))}${it('BTC category', esc(d.category_label || c.category || ''))}
            ${it('Extraction', `<span class="btc-ws-chip btc-ws-chip--${st[1]}">${st[0]}</span>`)}${it('Document receipt', `<span class="btc-ws-chip btc-ws-chip--${receipt[1]}">${esc(receipt[0])}</span>`)}
        </div><details class="mt-2" ${x.status === 'read' ? '' : 'open'}><summary class="small">Correct the invoice fields</summary><div class="mt-2">${wsInvoiceFields(c, d)}</div></details>`;
    }
    function wsParticipants(c, d) {
        const pax = d.focus_pax || {};
        const opts = Object.entries(pax).map(([code, name]) => `<option value="${esc(code)}" selected>${esc(code + ' - ' + name)}</option>`).join('');
        return `<div class="d-flex flex-wrap gap-2 mb-2" id="wsCounts"><span class="btc-ws-chip">Employees -</span><span class="btc-ws-chip">Guests -</span><span class="btc-ws-chip">Total -</span>${c.pax_count ? `<span class="btc-ws-chip">Requested pax ${esc(String(c.pax_count))}</span>` : ''}</div>
            <div class="row g-2"><div class="col-12"><label class="btc-label">Employee(s) on this bill (code or name, from the Employee Master) <span class="text-danger">*</span></label><select class="form-select form-select-sm btc-fx" name="pax[]" id="btcPunchPax" multiple>${opts}</select></div>
            ${c.guests ? `<div class="col-12 small"><span class="text-muted">Guests:</span> ${esc(c.guests)}</div>` : ''}</div>
            <details class="mt-2"><summary class="small">View the allocation (equal split; a line that names its employees goes only to them)</summary><div id="wsAlloc" class="mt-1 small text-muted">Choose the employee(s)…</div></details>`;
    }
    function wsAccountingInputs(c, d) {
        const P = d.punch || {};
        return `<div class="row g-2">
            <div class="col-md-4"><label class="btc-label">Type of expense <span class="btc-ws-src">Finance</span></label><select class="form-select form-select-sm btc-fx" name="focus_expense_type">${(FOCUSX.expense_types || []).map(t => `<option ${t === (c.focus_expense_type || (FOCUSX.expense_type_by_category || {})[c.category]) ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></div>
            <div class="col-md-4"><label class="btc-label">Activity (type of activity) <span class="btc-ws-src">Finance</span></label><input class="form-control form-control-sm btc-fx" name="focus_activity_type" value="${esc(c.focus_activity_type || '')}" list="btcDl_wsfat" placeholder="blank for travel / stay"><datalist id="btcDl_wsfat">${(FOCUSX.activity_types || []).map(o => `<option value="${esc(o)}">`).join('')}</datalist></div>
            <div class="col-md-4"><label class="btc-label">Activity head (optional) <span class="btc-ws-src">Finance</span></label><input class="form-control form-control-sm btc-fx" name="focus_activity_head" value="${esc(c.focus_activity_head || '')}" list="btcDl_wsfah" placeholder="All Activity"><datalist id="btcDl_wsfah">${(FOCUSX.activity_heads || []).map(o => `<option value="${esc(o)}">`).join('')}</datalist></div>
            <div class="col-md-4"><label class="btc-label">Mode (narration)</label><input class="form-control form-control-sm btc-fx" name="punch[_mode]" value="${esc(P.mode || '')}" maxlength="60"></div>
            <div class="col-md-8"><label class="btc-label">Narration remark (added at the end, optional)</label><input class="form-control form-control-sm btc-fx" name="punch[_narration_remark]" value="${esc(P.narration_remark || '')}" maxlength="200" placeholder="e.g. (TDS Deducted On Advance Payment)"></div>
        </div>
        <div class="row g-2 mt-1">
            <div class="col-md-9"><label class="btc-label">Expense ledger and sub ledger for this bill <span class="btc-ws-src">Finance</span></label>
                <select class="form-select form-select-sm" id="wsLedPick">${wsLedOpts(WS_ENT, P.ledger, P.sub, '- choose from the Focus ledgers -')}</select>
                <input type="hidden" class="btc-fx" name="punch[_ledger]" id="wsLedL" value="${esc(P.ledger || '')}"><input type="hidden" name="punch[_sub]" id="wsLedS" value="${esc(P.sub || '')}">
                <input type="hidden" name="punch[_alloc]" id="wsAllocH" value="${esc(JSON.stringify(WS_ALLOC))}">
                <div class="small text-muted mt-1" id="wsLedHint"></div></div>
        </div>
        <div class="small text-muted mt-2">Where the values come from: <span class="btc-ws-src">Finance</span> chosen here · <span class="btc-ws-src btc-ws-src--m">Master</span> employee account, entity and dimensions from the Employee Master · <span class="btc-ws-src btc-ws-src--s">BTC Settings</span> ledger and sub-ledger codes by type of expense (Focus ledgers) · <span class="btc-ws-src btc-ws-src--r">Rule</span> equal split, TDS by nature of payment, net payable.</div>`;
    }
    function wsPayment(c, d) {
        const a = d.advance || {};
        const row = (l, v, src) => `<tr><td class="text-muted">${esc(l)}${src ? ' <span class="btc-ws-src ' + src[1] + '">' + src[0] + '</span>' : ''}</td><td class="text-end">${v}</td></tr>`;
        return `<table class="table table-sm table-bordered small mb-0" style="max-width:520px">
            ${row('Gross invoice amount', '₹' + fmt(c.bill_amount || 0))}
            ${row('TDS' + (c.tds_section ? ' (' + esc(c.tds_section) + (c.tds_rate ? ' @ ' + esc(String(c.tds_rate)) + '%' : '') + ')' : ''), '₹' + fmt(c.tds_amount || 0), ['Rule', 'btc-ws-src--r'])}
            ${Number(c.tds_on_advance || 0) > 0 ? row('TDS already deducted on the advance', '₹' + fmt(c.tds_on_advance)) : ''}
            ${Number(a.requested || 0) > 0 ? row('Vendor advance paid', '₹' + fmt(a.paid || 0)) + row('Advance adjusted against this invoice', '₹' + fmt(c.advance_adjusted || 0)) + row('Advance balance outstanding', '₹' + fmt(a.balance || 0)) : row('Vendor advance', 'none')}
            ${row('Net payable', '<b>₹' + fmt(c.net_payable || (Number(c.bill_amount || 0) - Number(c.tds_amount || 0) - Number(c.advance_adjusted || 0))) + '</b>', ['Rule', 'btc-ws-src--r'])}
        </table><div class="small text-muted mt-1">TDS and the advance set-off are confirmed at Finance level verification (Focus entry step), as before.</div>`;
    }
    function wsRequest(c, d) {
        if (c.route === 'direct_bill') return `<div class="alert alert-light border small mb-0"><i class="ri-information-line"></i> Direct invoice - no BTC request or advance came before this bill.</div>`;
        const kvw = (l, v) => v ? `<div class="col-md-4"><p class="btc-label">${esc(l)}</p><div class="btc-val">${v}</div></div>` : '';
        const appr = (d.logs || []).filter(l => /approve|instruct|confirm_booking|booked/.test(l.action));
        const reqFiles = (d.files || []).filter(f => f.kind !== 'bill');
        const a = d.advance || {};
        return `<div class="row g-2">${kvw('Origin route', esc(d.route_label))}${kvw('BTC request', esc(c.case_no))}${kvw('Requesting employee', esc((c.emp_code || '') + ' - ' + (c.emp_name || '')))}${kvw('Department', esc(c.department_name))}
            ${kvw('Purpose', esc(c.purpose))}${kvw('Estimated amount', c.estimated_amount ? '₹' + fmt(c.estimated_amount) : '')}${kvw('Quotation', c.quotation_amount ? '₹' + fmt(c.quotation_amount) : '')}
            ${c.route === 'admin_booking' ? kvw('Admin booking', esc([c.vendor_name, c.booking_ref ? 'ref ' + c.booking_ref : '', c.booking_amount ? '₹' + fmt(c.booking_amount) : ''].filter(Boolean).join(' · '))) : ''}
            ${c.travel_from ? kvw('Journey', esc(c.travel_from + ' → ' + c.travel_to + ' · ' + (c.travel_date || '').substring(0, 10))) : ''}${c.pnr ? kvw('PNR / sector', esc((c.pnr || '') + ' ' + (c.travel_sector || ''))) : ''}</div>
            ${(d.persons || []).length ? `<p class="btc-label mt-2">Requested participants (${d.persons.length})</p><table class="table table-sm table-bordered small mb-2"><tr class="table-light"><th>Code</th><th>Name</th><th>Department</th></tr>${d.persons.map(p => `<tr><td>${esc(p.code || '')}</td><td>${esc(p.name || '')}</td><td>${esc(p.department || '')}</td></tr>`).join('')}</table>` : ''}
            ${Number(a.requested || 0) > 0 ? `<p class="btc-label mt-2">Advance</p><table class="table table-sm table-bordered small mb-2"><tr class="table-light"><th>Requested</th><th>Approved</th><th>Paid</th><th>TDS on advance</th><th>Adjusted</th><th>Refund</th><th>Balance</th></tr><tr><td>${fmt(a.requested)}</td><td>${a.approved === null ? '-' : fmt(a.approved)}</td><td>${fmt(a.paid)}</td><td>${fmt(a.tds)}</td><td>${fmt(a.adjusted)}</td><td>${fmt(a.refund)}</td><td class="fw-semibold">${fmt(a.balance)}</td></tr></table>` : ''}
            <p class="btc-label mt-2">Approvals</p>${appr.length ? appr.map(l => `<div class="small">${esc(l.at)} · ${esc(l.by)} · ${esc(l.action.replace(/_/g, ' '))}${l.remark ? ' - ' + esc(l.remark) : ''}</div>`).join('') : '<div class="small text-muted">None recorded.</div>'}
            ${reqFiles.length ? `<p class="btc-label mt-2">Request supportings</p>${reqFiles.map(f => `<a class="me-3 small" target="_blank" rel="noopener" href="${f.url}"><i class="ri-file-line"></i> ${esc(f.kind.replace(/_/g, ' '))}: ${esc(f.name)}</a>`).join('')}` : ''}`;
    }
    function wsHistory(d) {
        const L = (d.logs || []).slice().reverse();   // newest first
        return L.length ? `<table class="table table-sm table-bordered small mb-0"><thead class="table-light"><tr><th style="width:9rem">Date and time</th><th>Action</th><th>Status</th><th>User</th><th>Remarks</th></tr></thead><tbody>${L.map(l => `<tr><td class="text-nowrap">${esc(l.at)}</td><td>${esc(l.action.replace(/_/g, ' '))}</td><td class="text-nowrap">${l.from && l.from !== l.to ? esc(l.from) + ' → ' : ''}${esc(l.to)}</td><td>${esc(l.by || '')}</td><td>${esc(l.remark || '')}</td></tr>`).join('')}</tbody></table>` : '<div class="text-muted small">No history yet.</div>';
    }
    // the four tab panes - all inside #btcActForm, so the inputs of every tab are saved together
    function wsPanes(c, d) {
        return `<div class="tab-pane fade show active" id="wsTabPunch" role="tabpanel">
                ${wsCard('A', 'Invoice summary', wsSummaryA(c, d))}
                ${wsCard('B', 'Expense and business details - ' + ((d.punch || {}).title || 'bill'), `<div class="row g-2">${punchForm(c, d)}</div>`)}
                ${wsCard('C', 'Employee and guest allocation', wsParticipants(c, d))}
                ${wsCard('D', 'Accounting summary', '<div id="wsAccSum" class="small text-muted">Working out…</div>')}
                ${wsCard('E', 'Validation and exceptions', '<div id="wsValid" class="small text-muted">Checking…</div>')}
                <div class="row g-2 mt-1"><div class="col-md-8"><label class="btc-label">Remark (optional)</label><input class="form-control form-control-sm" name="remark"></div></div>
            </div>
            <div class="tab-pane fade" id="wsTabAcc" role="tabpanel">
                ${wsCard('', 'Focus entry inputs', wsAccountingInputs(c, d))}
                ${wsCard('', 'Employee-wise allocation and ledgers', '<div id="wsLedRows" class="small text-muted">Choose the employee(s)…</div>')}
                ${wsCard('', 'Employee BTC accounts, vendor JV and employee JV (Focus codes)', '<div id="btcFocusOut" class="small text-muted">Choose the employee(s) to see the Focus entry…</div>')}
                ${wsCard('', 'TDS, vendor advance and net payable', wsPayment(c, d))}
            </div>
            <div class="tab-pane fade" id="wsTabReq" role="tabpanel">${wsCard('', 'Request details', wsRequest(c, d))}</div>
            <div class="tab-pane fade" id="wsTabHist" role="tabpanel">${wsCard('', 'History (newest first)', wsHistory(d))}</div>`;
    }
    // sections C, D and E from the Focus entry worked out (nothing saved)
    function wsFill(r, c, d) {
        const s = r.summary || {};
        $('#wsCounts').html(`<span class="btc-ws-chip">Employees ${s.employees ?? 0}</span><span class="btc-ws-chip">Guests ${s.guests ?? 0}</span><span class="btc-ws-chip">Total ${(s.employees || 0) + (s.guests || 0)}</span>${s.requested_pax ? `<span class="btc-ws-chip ${s.requested_pax !== (s.employees || 0) + (s.guests || 0) ? 'btc-ws-chip--warn' : ''}">Requested pax ${s.requested_pax}</span>` : ''}`);
        const ppl = s.people || [];
        $('#wsAlloc').removeClass('text-muted').html(ppl.length ? `<table class="table table-sm table-bordered mb-0"><tr class="table-light"><th>Who</th><th>Type</th><th class="text-end">Amount ₹</th></tr>${ppl.map(p => `<tr><td>${esc((p.code ? p.code + ' - ' : '') + p.name)}</td><td>${p.kind === 'guest' ? 'Guest (direct expense)' : 'Employee (Employee BTC)'}</td><td class="text-end">${fmt(p.amount)}</td></tr>`).join('')}</table>` : '<span class="text-muted">No employee or guest yet.</span>');
        const rows = s.rows || [];
        $('#wsLedRows').removeClass('text-muted').html(wsLedRows(rows));
        $('#wsLedRows .wsRowPick').on('change', function () {
            const k = $(this).closest('tr').data('key'), v = String($(this).val() || '');
            if (v) { const [l, sb] = v.split('||'); WS_ALLOC[k] = {l: l, s: sb || 'N/A'}; } else delete WS_ALLOC[k];
            wsAllocSave();
        });
        $('#wsAllTick').on('change', function () { $('#wsLedRows .wsTick').prop('checked', this.checked); });
        $('#wsBulkDo, #wsBulkClear').on('click', function () {
            const v = this.id === 'wsBulkDo' ? String($('#wsBulkPick').val() || '') : '';
            if (this.id === 'wsBulkDo' && !v) return;
            $('#wsLedRows .wsTick:checked').each(function () { const k = $(this).closest('tr').data('key');
                if (v) { const [l, sb] = v.split('||'); WS_ALLOC[k] = {l: l, s: sb || 'N/A'}; } else delete WS_ALLOC[k]; });
            wsAllocSave();
        });
        const sug = rows.filter(x => x.source === 'suggested' && !x.error);
        $('#wsLedHint').html(sug.length ? 'Not chosen yet - the Focus ledgers suggest <b>' + esc(sug[0].ledger + ' / ' + (sug[0].sub || 'N/A')) + '</b> for ' + esc(sug[0].type) + '. <a href="#" id="wsUseSug">Use it</a>' : '');
        $('#wsUseSug').on('click', function () { const v = sug[0].ledger + '||' + (sug[0].sub || 'N/A'); if (!$('#wsLedPick option').filter((i, o) => o.value === v).length) $('#wsLedPick').append(`<option value="${esc(v)}">${esc(v.replace('||', ' / '))}</option>`); $('#wsLedPick').val(v).trigger('change'); return false; });
        const checks = r.check || [], fails = checks.filter(x => !['Pass', 'Held'].includes(x.result));
        const ready = !fails.length && !(s.errors || []).length && s.balanced !== false;
        const line = (l, v, b) => `<div class="d-flex justify-content-between ${b ? 'fw-semibold border-top pt-1 mt-1' : ''}"><span class="text-muted">${esc(l)}</span><span>₹${fmt(v || 0)}</span></div>`;
        $('#wsAccSum').removeClass('text-muted').html(`<div style="max-width:420px">${line('Gross invoice amount', s.gross)}${line('Employee allocation (Employee BTC)', s.employee_alloc)}${line('Direct expense allocation (guests)', s.direct_alloc)}${line('TDS', s.tds)}${line('Advance adjusted', s.advance_adjusted)}${line('Final net payable', s.net_payable, true)}</div>
            <div class="mt-2"><span class="btc-ws-chip btc-ws-chip--${ready ? 'ok' : 'bad'}">${ready ? 'Ready for Focus Export' : 'Not ready - see E'}</span> <a href="#" class="small ms-2" onclick="$('[data-bs-target=\\'#wsTabAcc\\']').trigger('click');return false;">Accounting details</a></div>`);
        // E: passed / warnings / blocking / pending documents - each once
        const pass = [], warn = [], block = [], docs = [];
        checks.forEach(x => (x.result === 'Pass' ? pass : (x.result === 'Held' ? warn : block)).push((x.type === 'JV' ? 'Vendor JV' : 'Employee JV') + (x.result === 'Pass' ? ' complete' : ': ' + (x.problems || x.result))));
        (s.errors || []).forEach(e => block.push(e));
        if (r.ledger_error) block.push(r.ledger_error);
        if (s.balanced === false) block.push('The allocation does not add up to the invoice amount.'); else if (s.gross) pass.push('Allocation adds up to the invoice amount');
        ((d.extraction || {}).missing || []).forEach(m => block.push('Required, still empty: ' + m));
        if ((d.extraction || {}).breakup) block.push(d.extraction.breakup);
        if ((d.duplicates || []).length) warn.push('Possible duplicate invoice: ' + d.duplicates.map(x => x.case_no + ' (' + x.bill_no + ', ₹' + fmt(x.bill_amount) + ')').join(', ')); else pass.push('No duplicate invoice found');
        if ((d.claim_overlaps || []).length) warn.push('Also in the employee\'s own expense claim: ' + d.claim_overlaps.map(o => o.type + ' ' + o.date + ' ₹' + fmt(o.amount)).join('; '));
        if (d.gstin_ok === false) warn.push('Vendor GSTIN ' + (c.vendor_gstin || '') + ' is not a valid GSTIN');
        if (s.requested_pax && s.requested_pax !== (s.employees || 0) + (s.guests || 0)) warn.push('Requested pax ' + s.requested_pax + ' differs from the ' + ((s.employees || 0) + (s.guests || 0)) + ' on this bill');
        if (rows.some(x => x.source === 'suggested')) warn.push('Expense ledger not chosen by Finance - the Focus ledgers\' suggestion is used (Accounting Details tab)');
        (d.pending || []).forEach(p => docs.push(p));
        // each problem once (the vendor JV, the employee JV and the summary can report the same one)
        const once = a => { const seen = new Set(); return a.filter(x => { const k = String(x).replace(/^(Vendor|Employee) JV: /, '').trim().toLowerCase(); if (seen.has(k)) return false; seen.add(k); return true; }); };
        block.splice(0, block.length, ...once(block)); warn.splice(0, warn.length, ...once(warn));
        const grp = (t, cls, arr) => arr.length ? `<details ${cls === 'bad' ? 'open' : ''} class="mb-1"><summary><span class="btc-ws-chip btc-ws-chip--${cls}">${t} ${arr.length}</span></summary><ul class="mb-1 mt-1">${arr.map(a => '<li>' + esc(a) + '</li>').join('')}</ul></details>` : '';
        $('#wsValid').removeClass('text-muted').html(grp('Blocking', 'bad', block) + grp('Warnings to review', 'warn', warn) + grp('Pending documents', 'warn', docs) + grp('Passed', 'ok', pass) || '<span class="text-muted">Nothing to show.</span>');
    }
    // the invoice viewer: document selector, page via the PDF viewer, zoom, fit to width, rotate, download, full screen
    function wsViewer(d) {
        const docs = (d.files || []).slice().sort((a, b) => (a.kind === 'bill' ? -1 : 0) - (b.kind === 'bill' ? -1 : 0));
        if (!docs.length) return '<div class="p-4 text-muted small">No document attached.</div>';
        return `<div class="btc-ws-vtools">
                <select class="form-select form-select-sm" id="wsDoc" style="max-width:55%">${docs.map((f, i) => `<option value="${i}">${esc(f.kind.replace(/_/g, ' '))}: ${esc(f.name)}</option>`).join('')}</select>
                <div class="btn-group btn-group-sm"><button type="button" class="btn btn-light" data-v="out" title="Zoom out"><i class="ri-zoom-out-line"></i></button><button type="button" class="btn btn-light" data-v="in" title="Zoom in"><i class="ri-zoom-in-line"></i></button><button type="button" class="btn btn-light" data-v="fit" title="Fit to width"><i class="ri-aspect-ratio-line"></i></button><button type="button" class="btn btn-light" data-v="rot" title="Rotate"><i class="ri-clockwise-line"></i></button><a class="btn btn-light" id="wsDl" title="Download" download><i class="ri-download-2-line"></i></a><button type="button" class="btn btn-light" data-v="full" title="Full screen"><i class="ri-fullscreen-line"></i></button></div>
            </div><div class="btc-ws-canvas" id="wsCanvas"></div>`;
    }
    function wsViewerBind(d) {
        const docs = (d.files || []).slice().sort((a, b) => (a.kind === 'bill' ? -1 : 0) - (b.kind === 'bill' ? -1 : 0));
        let z = 1, rot = 0;
        const show = () => {
            const f = docs[Number($('#wsDoc').val() || 0)]; if (!f) return;
            const pdf = /\.pdf$/i.test(f.name), t = `transform:rotate(${rot}deg) scale(${z});transform-origin:top center;`;
            $('#wsDl').attr('href', f.url);
            $('#wsCanvas').html(pdf ? `<iframe src="${f.url}#toolbar=1&view=FitH" title="Invoice" style="width:100%;height:100%;border:0;background:#fff;${t}"></iframe>` : `<img src="${f.url}" alt="Invoice" style="width:100%;background:#fff;${t}">`);
        };
        $('#wsDoc').on('change', () => { z = 1; rot = 0; show(); });
        $('.btc-ws-vtools [data-v]').on('click', function () {
            const v = $(this).data('v');
            if (v === 'in') z = Math.min(3, z + 0.25); else if (v === 'out') z = Math.max(0.5, z - 0.25); else if (v === 'fit') { z = 1; rot = 0; } else if (v === 'rot') rot = (rot + 90) % 360;
            else if (v === 'full') { const el = document.getElementById('wsViewer'); if (el && el.requestFullscreen) el.requestFullscreen(); return; }
            show();
        });
        show();
    }
    function openCase(id) {
        $.get('{{ url('btc/case') }}/' + id, function (d) {
            const c = d.case, steps = (c.route === 'admin_booking' ? FLOW_A : (c.route === 'direct_bill' ? ['pending_receipt', 'scanned'] : [])).concat(FLOW), at = steps.indexOf(c.status);
            $('#btcCaseTitle').html(`<span class="btc-casehead">${esc(c.case_no)} ${SHOW_FLOW ? `<span class="btc-pill btc-pill--${(TONES[c.status] || 'stop')}">${esc(d.status_label)}</span>` : `<span class="btc-pill btc-pill--${(SHORT_TONES_W[d.short_status] || 'wait')}">${esc(d.short_status)}</span>`}</span>`);   // BTC-UI-01; BTC-MYREQ-01: one word for the requester
            const flow = steps.map((s, i) => `<span class="btc-step ${i < at ? 'done' : (i === at ? 'now' : '')}">${STATUS[s]}</span>`).join(' › ');
            const files = d.files.map(f => `<a class="me-3" target="_blank" href="${f.url}"><i class="ri-file-line"></i> ${esc(f.kind.replace('_', ' '))}: ${esc(f.name)}</a>`).join('') || '<span class="text-muted">none</span>';
            const logs = d.logs.map(l => `<div class="btc-log"><b>${esc(l.at)}</b> ${esc(l.by)} · ${esc(l.action.replace(/_/g, ' '))} → ${esc(l.to)}${l.remark ? '<br>' + esc(l.remark) : ''}</div>`).join('');
            const acts = d.actions.map(a => `<button class="btn btn-sm ${['return', 'manager_reject', 'manager_return', 'cancel', 'discard_scan', 'adv_fin_reject', 'verify1_return', 'verify1_reject', 'fin_return', 'fin_reject', 'payment_failed', 'hold'].includes(a) ? 'btn-outline-danger' : 'btn-outline-primary'} me-1 mb-1" data-act="${a}">${LABEL[a] || a}</button>`).join('');
            const body = `${d.correction ? `<div class="alert alert-warning py-2 px-3 small mb-2"><i class="ri-arrow-go-back-line"></i> <b>Returned for correction</b> by ${esc(d.correction.by || 'the manager')} on ${esc(d.correction.at || '')}: ${esc(d.correction.remark)}. Use <b>Submit</b> below to correct the details and send it again.</div>` : ''}${SHOW_FLOW ? '<div class="mb-2">' + flow + '</div>' : ''}${billFormat(d)}
                <div class="row g-2 mb-2">${kv('Route', esc(d.route_label))}${c.bill_source ? kv('Bill received from', esc((d.stamps || {}).source)) : ''}${kv('Category', esc(d.category_label))}${kv('Employee', esc(c.emp_code + ' - ' + c.emp_name))}${kv('Department', esc(c.department_name))}
                ${kv('Purpose', esc(c.purpose))}${c.travel_from ? kv('Journey', esc(c.travel_from + ' → ' + c.travel_to + ' · ' + (c.trip_type === 'round_trip' ? 'Round-trip' : 'One-way') + ' · ' + (c.travel_date || '').substring(0, 10) + (c.return_date ? ' / return ' + c.return_date.substring(0, 10) : ''))) : ''}${c.pickup_time ? kv('Pickup', esc(c.pickup_time + (c.vehicle_type ? ' · ' + c.vehicle_type + ' asked' : ''))) : ''}${c.vehicle_no ? kv('Vehicle booked', esc((c.booked_vehicle_type || '') + ' ' + c.vehicle_no + ' · driver ' + (c.driver_name || '') + ' ' + (c.driver_phone || '') + (c.vehicle_available === 'N' ? ' · instead of ' + (c.vehicle_type || '') + ': ' + (c.alt_vehicle_reason || '') : ''))) : ''}${c.return_pnr || c.return_booking_ref ? kv('Return booking', esc([c.return_pnr && 'PNR ' + c.return_pnr, c.return_sector, c.return_booking_ref && 'ref ' + c.return_booking_ref].filter(Boolean).join(' · '))) : ''}${c.booking_type ? kv('Booking type', esc(BOOKING_TYPES[c.booking_type] || c.booking_type)) : ''}${c.booking_for ? kv('Booking for', c.booking_for === 'self' ? 'Self' : 'Team + Guest') : ''}${c.travel_class ? kv('Class', esc('asked ' + c.travel_class + (c.proposed_class ? ' · proposed ' + c.proposed_class + ' (' + (c.class_approval || '') + ')' : '') + (c.booked_class ? ' · booked ' + c.booked_class : '') + (c.seat_available ? ' · seat ' + (c.seat_available === 'Y' ? 'available' : 'not available') : ''))) : ''}${c.request_remarks ? kv('Remarks', esc(c.request_remarks)) : ''}${kv('Vendor', esc(c.vendor_name) + (c.new_vendor ? ' (new)' : ''))}${c.travel_from ? '' : kv(c.category === 'hotel' ? 'Stay' : 'Service', esc((c.service_from || '').substring(0, 10) + ' – ' + (c.service_to || '').substring(0, 10)))}${kv('Manager', esc(d.manager))}
                ${kv('Quotation ₹', fmt(c.quotation_amount))}${kv('Advance ₹', fmt(c.advance_amount))}${kv('Bill', esc((c.bill_no || '') + ' ' + (c.bill_date || '').substring(0, 10)))}${kv('Bill ₹', fmt(c.bill_amount))}
                ${kv('TDS ₹', fmt(c.tds_amount))}${kv('Net payable ₹', fmt(c.net_payable))}${['air', 'train', 'bus'].includes(c.category) ? kv('PNR / sector', esc((c.pnr || '') + ' ' + (c.travel_sector || ''))) : ''}${kv('Bill source', esc((d.stamps || {}).source))}${kv('Uploaded', esc((d.stamps || {}).uploaded))}${kv('DMS', esc((d.stamps || {}).dms))}${kv('Verifier 1', esc((d.stamps || {}).verify1))}${kv('Focus entry', esc((d.stamps || {}).focus))}${kv('Finance approval', esc((d.stamps || {}).approved))}
                ${kv('Paid', c.paid_amount ? '₹' + fmt(c.paid_amount) + ' on ' + esc((c.paid_on || '').substring(0, 10)) + ' · ' + esc(c.utr_number) : '')}${kv('Waiting for', esc(d.pending.join(', ')))}
                ${c.pax_count ? kv('Pax', esc(String(c.pax_count))) : ''}${(d.persons || []).length ? '' : (c.travellers ? kv('Employees', esc((() => { try { return JSON.parse(c.travellers).map(t => t.code + ' ' + t.name).join(', '); } catch (e) { return ''; } })())) : '')}${(d.persons || []).length || !c.guests ? '' : kv('Guests', esc(c.guests))}${c.bill_forwarded_dms_on ? kv('Bill to DMS', esc(c.bill_forwarded_dms_on.substring(0, 10))) : ''}${kv('Pending with', esc(SHOW_FLOW ? d.pending_with : d.pending_dept))}${d.stages ? ['booking', 'advance', 'invoice'].map(k => kv(k[0].toUpperCase() + k.slice(1) + ' status', d.stages[k] && d.stages[k] !== '-' ? esc(d.stages[k]) : '')).join('') : ''}${kv('Estimated ₹', fmt(c.estimated_amount))}${(() => { try { const it = JSON.parse(c.estimate_items || '[]'); return it.length ? kv('Estimate items', esc(it.map(x => x.h + ' ₹' + fmt(x.a)).join(', '))) : ''; } catch (e) { return ''; } })()}${c.vendor_contact_name || c.vendor_contact_mobile || c.vendor_contact_email ? kv('Vendor contact', esc([c.vendor_contact_name, c.vendor_contact_mobile, c.vendor_contact_email].filter(Boolean).join(' · '))) : ''}${kv('Booking', c.booking_ref ? esc(c.booking_ref + ' · ₹' + fmt(c.booking_amount) + ' · ' + (c.booking_date || '').substring(0, 10) + ' · ' + (c.booking_status || '')) : '')}${kv('Activity completed', esc((c.activity_completed_on || '').substring(0, 10)))}</div>
                ${(d.persons || []).length ? `<div class="mb-2"><p class="btc-label">Travellers / persons (${d.persons.length}${c.pax_count && Number(c.pax_count) !== d.persons.length ? ' of ' + esc(String(c.pax_count)) + ' entered' : ''})</p><table class="table table-sm table-bordered small mb-0"><tr class="table-light"><th style="width:3rem">Sr.</th><th style="width:7rem">Emp code</th><th>Name</th><th>Department</th></tr>${d.persons.map((p, i) => `<tr><td>${i + 1}</td><td>${p.code ? esc(p.code) : '<span class="text-muted">Guest</span>'}</td><td>${esc(p.name)}</td><td>${p.dept ? esc(p.dept) : '<span class="text-muted">-</span>'}</td></tr>`).join('')}</table></div>` : ''}
                ${Number(d.advance.requested) > 0 ? `<div class="mb-2"><p class="btc-label">Advance</p><table class="table table-sm table-bordered small mb-0"><tr class="table-light"><th>Requested</th><th>Approved</th><th>Actually paid</th><th>TDS on advance</th><th>Outstanding</th><th>Adjusted against invoice</th><th>Refund received</th><th>Balance outstanding</th><th>Finance approval</th></tr>
                    <tr><td>${fmt(d.advance.requested)}</td><td>${d.advance.approved === null ? '-' : fmt(d.advance.approved)}</td><td>${fmt(d.advance.paid)}${c.advance_payment_ref ? '<div class="text-muted">' + esc(c.advance_payment_ref) + '</div>' : ''}</td><td>${fmt(d.advance.tds)}</td><td>${fmt(d.advance.outstanding)}</td><td>${fmt(d.advance.adjusted)}</td><td>${fmt(d.advance.refund)}</td><td class="fw-semibold">${fmt(d.advance.balance)}</td><td>${esc(({approved: 'Approved', instructed: 'Instructed', rejected: 'Rejected'})[(d.adv || {}).stage] || (c.status === 'advance_requested' ? 'Pending' : '-'))}${(d.adv || {}).approved ? '<div class="text-muted">' + esc(d.adv.approved) + '</div>' : ''}${(d.adv || {}).instructed ? '<div class="text-muted">Instructed ' + esc(d.adv.instructed) + (d.adv.ref ? ' · ' + esc(d.adv.ref) : '') + '</div>' : ''}</td></tr></table></div>` : ''}
                ${(d.exceptions || []).length ? `<div class="alert alert-warning py-1 px-2 small mb-2"><b>Exceptions:</b><ul class="mb-0">${d.exceptions.map(e => '<li><b>' + esc(e.label) + ':</b> ' + esc(e.detail) + '</li>').join('')}</ul><a href="{{ route('btc.exceptions') }}">Exception Queue</a></div>` : ''}
                ${(d.journal || []).length ? `<div class="mb-2"><p class="btc-label">Accounting (Focus JV${c.jv_no ? ' ' + esc(c.jv_no) : ''})</p>${journalTable(d.journal)}${[c.dim_function, c.dim_vertical, c.dim_region, c.dim_activity, c.dim_crop].filter(Boolean).length ? '<div class="small text-muted">' + esc([c.dim_function, c.dim_vertical, c.dim_region, c.dim_activity, c.dim_crop].filter(Boolean).join(' · ')) + '</div>' : ''}</div>` : ''}
                ${c.on_hold ? `<div class="alert alert-danger py-1 px-2 small mb-2"><b>Financial hold:</b> ${esc(c.hold_reason || '')} - payment, approval and closure are blocked until released.</div>` : ''}
                ${(d.claim_overlaps || []).length ? `<div class="alert alert-warning py-1 px-2 small mb-2"><b>Also claimed by the employee:</b> ${d.claim_overlaps.map(o => esc(o.type + ' ' + o.date + ' ₹' + fmt(o.amount) + ' (' + o.status + ')')).join('; ')}</div>` : ''}
                ${(d.overdue_advances || []).length ? `<div class="alert alert-warning py-1 px-2 small mb-2"><b>Unsettled earlier advance(s):</b> ${d.overdue_advances.map(esc).join(', ')}</div>` : ''}
                ${(d.payments || []).length ? `<div class="mb-2"><p class="btc-label">Payments</p><table class="table table-sm table-bordered small mb-0"><tr class="table-light"><th>Date</th><th>Mode</th><th>UTR</th><th>Bank ref</th><th class="text-end">Amount ₹</th><th>Status</th></tr>${d.payments.map(p => `<tr class="${p.status === 'failed' ? 'text-decoration-line-through text-muted' : ''}"><td>${esc(p.on || '')}</td><td>${esc(p.mode || '')}</td><td>${esc(p.utr || '')}</td><td>${esc(p.bank_ref || '')}</td><td class="text-end">${fmt(p.amount)}</td><td>${p.status === 'failed' ? 'Failed: ' + esc(p.failed_reason || '') : 'Paid'}</td></tr>`).join('')}</table></div>` : ''}
                ${(d.closure_gaps || []).length && c.status === 'paid' ? `<div class="alert alert-secondary py-1 px-2 small mb-2"><b>Before closing:</b><ul class="mb-0">${d.closure_gaps.map(g => '<li>' + esc(g) + '</li>').join('')}</ul></div>` : ''}
                ${c.doc_waived_kinds ? `<div class="small text-muted mb-2">Documents waived (${esc(c.doc_waived_kinds.replace('boarding_pass', 'boarding pass').replace('original', 'original bill'))}): ${esc(c.doc_waiver_reason || '')}</div>` : ''}
                ${extractTable(c, d)}
                ${(() => {   // BTC-BUS-01: passenger-wise details with eligible class
                    let px = []; try { px = JSON.parse(c.passengers_json || '[]'); } catch (e) { px = []; }
                    return px.length ? `<div class="mb-2"><p class="btc-label">Passengers (${px.length})</p><table class="table table-sm table-bordered mb-0" style="font-size:12px"><tr class="table-light"><th>No.</th><th>Type</th><th>Employee code</th><th>Name</th><th>Eligible class</th><th>Asked</th></tr>${px.map((p, i) => `<tr><td>${i + 1}</td><td>${p.type === 'guest' ? 'Guest' : 'Employee'}</td><td>${esc(p.code || '-')}</td><td>${esc(p.name || '')}</td><td>${esc(p.eligible || '')}</td><td>${esc(c.travel_class || '')}</td></tr>`).join('')}</table></div>` : '';
                })()}
                <div class="mb-2"><p class="btc-label">Files</p>${files}</div>
                <div class="mb-2">${acts || '<span class="text-muted small">No step for you at this stage.</span>'}</div>
                <form id="btcActForm" class="row g-2 mb-3" style="display:none" enctype="multipart/form-data"></form>
                ${d.can_history ? `<p class="btc-label">History</p>${logs}`
                    : ((d.remarks || []).length ? `<p class="btc-label">Remarks</p>${d.remarks.map(r => `<div class="small mb-1"><span class="text-muted">${esc(r.at)} · ${esc(r.by || '')} · ${esc(String(r.action).replace(/_/g, ' '))}</span><br>${esc(r.remark)}</div>`).join('')}` : '')}`;
            // point 96 part B (15 Dec 2026): the Punch Screen workspace when the bill is to be punched by Finance
            WS_MODE = SHOW_FLOW && c.status === 'bill_submitted' && (d.actions || []).includes('confirm_extraction');
            WS_ENT = Number(c.company_id) === 11 ? 'VVNR' : 'VNR'; WS_LEDOPT = d.ledger_options || {}; WS_ALLOC = Object.assign({}, (d.punch || {}).alloc || {});
            $('#btcCaseModal .modal-dialog').toggleClass('modal-fullscreen btc-ws-dialog', WS_MODE);
            if (WS_MODE) {
                const others = d.actions.filter(a => !['save_extraction', 'confirm_extraction'].includes(a));
                const danger = ['return', 'discard_scan', 'hold', 'cancel'];
                $('#btcCaseTitle').html(`<span class="btc-casehead">${esc(c.case_no)} <span class="btc-pill btc-pill--${(TONES[c.status] || 'stop')}">${esc(d.status_label)}</span></span>
                    <span class="small text-muted ms-2">${esc(c.vendor_name || 'vendor not known')} · ${esc(d.route_label || '')}${c.route !== 'direct_bill' ? ' · request ' + esc(c.case_no) : ''}${Number((d.advance || {}).requested || 0) > 0 ? ' · advance ₹' + fmt((d.advance || {}).paid || (d.advance || {}).requested) : ''}</span>`);
                $('#btcCaseBody').html(`<div class="btc-ws">
                    <div class="btc-ws-left" id="wsViewer">${wsViewer(d)}</div>
                    <div class="btc-ws-right">
                        <ul class="nav nav-tabs btc-ws-tabs" role="tablist">
                            <li class="nav-item"><button type="button" class="nav-link active" data-bs-toggle="tab" data-bs-target="#wsTabPunch">Invoice Punching</button></li>
                            <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#wsTabAcc">Accounting Details</button></li>
                            <li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#wsTabReq">Request Details</button></li>
                            ${d.can_history ? `<li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#wsTabHist">History</button></li>` : ''}
                        </ul>
                        <div class="btc-ws-scroll"><form id="btcActForm" class="tab-content" enctype="multipart/form-data"></form></div>
                    </div>
                    <div class="btc-ws-bar">
                        <div id="wsOther" class="btc-ws-other" style="display:none"><form id="wsOtherForm" class="row g-2" enctype="multipart/form-data"></form></div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            ${d.actions.includes('save_extraction') ? '<button type="button" class="btn btn-sm btn-outline-primary" data-ws="save_extraction"><i class="ri-save-3-line"></i> Save punch</button>' : ''}
                            <button type="button" class="btn btn-sm btn-primary" data-ws="confirm_extraction"><i class="ri-upload-2-line"></i> Focus Export (save, send to Finance verification)</button>
                            <span class="flex-grow-1"></span>
                            ${others.map(a => `<button type="button" class="btn btn-sm ${danger.includes(a) ? 'btn-outline-danger' : 'btn-outline-secondary'}" data-wsother="${a}">${LABEL[a] || a}</button>`).join('')}
                            <button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Close</button>
                        </div>
                    </div>
                    <button type="button" class="d-none" id="btcWsBoot" data-act="confirm_extraction"></button>
                </div>`);
            } else {
            // BTC-V2: the original invoice beside the data, to compare (Finance side)
            const bf = d.bill_file;
            $('#btcCaseBody').html(bf && SHOW_FLOW ? `<div class="row g-3"><div class="col-lg-5"><p class="btc-label">Original invoice · <a target="_blank" rel="noopener" href="${bf.url}">open in a new tab</a></p>${bf.pdf ? `<iframe src="${bf.url}" title="Invoice" style="width:100%;height:75vh;border:1px solid #e5e7eb;border-radius:6px"></iframe>` : `<img src="${bf.url}" alt="Invoice" style="max-width:100%;border:1px solid #e5e7eb;border-radius:6px">`}</div><div class="col-lg-7">${body}</div></div>` : body);
            }
            $('#btcCaseBody [data-act]').on('click', function () {
                const a = $(this).data('act');
                $('#btcActForm').data('case', c.id).html(actionForm(a, d) + `<div class="col-12"><input type="hidden" name="action" value="${a}"><button type="button" class="btn btn-sm btn-primary" id="btcDo">${LABEL[a]}</button></div>`).show();
                $('#btcPreview').on('click', function () {   // BTC-FIN-02: nothing is saved
                    $.ajax({url: '{{ url('btc/case') }}/' + c.id + '/preview', method: 'POST', data: new FormData($('#btcActForm')[0]), processData: false, contentType: false, headers: {'X-CSRF-TOKEN': CSRF}})
                        .done(r => $('#btcPreviewOut').html(journalTable(r.lines) + `<div class="small mt-1">TDS ₹${fmt(r.tds)} (${esc(r.section)}) · Net payable ₹${fmt(r.net)}</div>`))
                        .fail(x => $('#btcPreviewOut').html('<div class="text-danger small">' + esc((x.responseJSON && x.responseJSON.message) || 'Preview failed') + '</div>'));
                });
                if ($('#btcActForm .btc-tds-sum').length) { $('#btcActForm').data('tdsCase', c); tdsSum($('#btcActForm'), c); }
                $('#btcActForm .btc-vpick').each(function () { if ($.fn.select2) $(this).select2({dropdownParent: $('#btcCaseModal'), width: '100%', allowClear: true, placeholder: 'Type to search the vendor'}); });
                $('#btcReread').on('click', function () {   // BTC-V2: read the attached invoice again (fills empty fields)
                    $('#btcRereadMsg').text('Reading…');
                    $.ajax({url: '{{ url('btc/case') }}/' + c.id + '/reread', method: 'POST', headers: {'X-CSRF-TOKEN': CSRF}})
                        .done(r => { Swal.fire(r.success ? 'Read' : 'Not read', r.message, r.success ? 'success' : 'warning'); openCase(c.id); })
                        .fail(x => $('#btcRereadMsg').text((x.responseJSON && x.responseJSON.message) || 'Could not read the invoice.'));
                });
                // BTC-FOCUS-02: the Focus entry worked out from the inputs (nothing saved)
                const focusOut = function () {
                    if (!$('#btcFocusOut').length) return;
                    const fd = new FormData($('#btcActForm')[0]);
                    $.ajax({url: '{{ url('btc/case') }}/' + c.id + '/focus-preview', method: 'POST', data: fd, processData: false, contentType: false, headers: {'X-CSRF-TOKEN': CSRF}})
                        .done(r => { $('#btcFocusOut').removeClass('text-muted').html(focusHtml(r)); if (WS_MODE) wsFill(r, c, d); })
                        .fail(x => $('#btcFocusOut').html('<div class="text-danger">' + esc((x.responseJSON && x.responseJSON.message) || 'Could not work out the Focus entry') + '</div>'));
                };
                $('#btcActForm .btc-fx').on('change', focusOut);
                // BTC-FLOW-18: employees from the Employee Master (code or name)
                if ($.fn.select2 && $('#btcPunchPax').length) {
                    $('#btcPunchPax').select2({dropdownParent: $('#btcCaseModal'), width: '100%', placeholder: 'Type employee code or name', minimumInputLength: 2,
                        ajax: {url: '{{ route('btc.approvers') }}', delay: 250, data: p => ({q: p.term, codes: 1}), processResults: r => ({results: r})}});
                }
                // BTC-PUNCH-02: rows added / removed, row totals and the totals of the form
                const pNum = v => Number(String(v || '').replace(/,/g, '')) || 0;
                const pRenumber = () => $('#btcActForm .btc-ptable').each(function () {
                    const t = $(this).data('t');
                    $(this).find('.btc-prow').each(function (i) { $(this).find('.btc-pno').text(i + 1); $(this).find('[name]').each(function () { this.name = this.name.replace(new RegExp('\\[_t\\]\\[' + t + '\\]\\[[^\\]]+\\]'), '[_t][' + t + '][' + i + ']'); }); });
                });
                const pTotals = () => {
                    const defs = (d.punch || {}).table_defs || {}, msg = [];
                    Object.entries(defs).forEach(([t, td]) => {
                        let sum = 0;
                        $('#btcActForm .btc-prow[data-t="' + t + '"]').each(function () {
                            const $r = $(this), g = k => pNum($r.find('[data-k="' + k + '"]').val());
                            if (td.total && (td.plus || []).length) {
                                let v = (td.plus || []).reduce((s, k) => s + g(k), 0) - (td.minus || []).reduce((s, k) => s + g(k), 0);
                                if (td.gst) v = v * (1 + g(td.gst) / 100);
                                const $tot = $r.find('[data-k="' + td.total + '"]');
                                if (!$tot.data('typed')) $tot.val(v ? Math.round(v * 100) / 100 : '');
                            }
                            if (td.total) sum += g(td.total);
                        });
                        if (td.total) { $('#btcActForm .btc-ptot[data-t="' + t + '"]').text('Total ' + td.cols[td.total] + ': ₹' + fmt(sum)); msg.push(sum); }
                    });
                    const F = k => pNum($('#btcActForm [data-k="' + k + '"]').first().val());
                    if ((d.punch || {}).form === 'air') {
                        const overall = (msg[0] || 0) + F('Service Charge') + F('Service Charge GST'), inv = F('Total Fare');
                        $('#btcPunchTotals').html('Overall total (legs + service charge) ₹' + fmt(overall) + (inv && Math.abs(inv - overall) > 1 ? ' <span class="text-danger">does not match the invoice total ₹' + fmt(inv) + '</span>' : ''));
                    }
                    if ((d.punch || {}).form === 'vehicle') {
                        const oc = F('Total Amount') - F('Total KM') * F('Per KM Rate'), $o = $('#btcActForm [data-k="Other Charges"]');
                        if (F('Total Amount') && !$o.data('typed')) $o.val(Math.round(oc * 100) / 100);
                    }
                };
                $('#btcActForm').on('input', '.btc-pf', function () { if (/Total|Other Charges/.test($(this).data('k')) && this.value !== '') $(this).data('typed', 1); pTotals(); });
                $('#btcActForm').on('click', '.btc-padd', function () {
                    const t = $(this).data('t'), $w = $(this).closest('.btc-ptable'), html = $w.find('template.btc-ptpl').html().replace(/__I__/g, 999);
                    if ($w.data('block')) $(this).before(html); else $w.find('tbody').append(html);
                    pRenumber(); pTotals();
                });
                $('#btcActForm').on('click', '.btc-pdel', function () { $(this).closest('.btc-prow').remove(); pRenumber(); pTotals(); });
                pTotals();
                focusOut();
                $('#btcDo').on('click', function () {
                    if (!checkAmounts($('#btcActForm'))) return;   // BTC-AMT-01
                    const $af = $('#btcActForm');   // BTC-REQ-27: vendor name is mandatory when booking / updating the vendor
                    if ($af.find('.btc-vpick').length && !$af.find('.btc-vpick').val() && !String($af.find('[name=vendor_name]').val() || '').trim()) { Swal.fire('Vendor needed', 'Choose the vendor from the list or type its name.', 'warning'); return; }
                    $.ajax({url: '{{ url('btc/case') }}/' + c.id + '/act', method: 'POST', data: new FormData($('#btcActForm')[0]), processData: false, contentType: false, headers: {'X-CSRF-TOKEN': CSRF}})
                        .done(r => { Swal.fire('Done', r.message, 'success'); if (r.download) window.location.href = r.download; openCase(c.id); $(document).trigger('btc:changed'); })   // BTC-FLOW-18: the Focus import sheet of the bill
                        .fail(x => Swal.fire('Not done', (x.responseJSON && x.responseJSON.message) || 'Error', 'warning'));
                });
            });
            if (WS_MODE) {
                $('#btcWsBoot').trigger('click');
                $('#btcDo').closest('.col-12').addClass('d-none');
                wsViewerBind(d);
                $('#wsLedPick').on('change', function () { const [l, sb] = String($(this).val() || '').split('||'); $('#wsLedS').val(l ? (sb || 'N/A') : ''); $('#wsLedL').val(l || '').trigger('change'); });
                if ($.fn.select2) $('#wsLedPick').select2({dropdownParent: $('#btcCaseModal'), width: '100%'});
                // Save punch / Focus Export: the same form and checks as before
                $('#btcCaseBody [data-ws]').on('click', function () {
                    $('#btcActForm input[name=action]').val($(this).data('ws'));
                    $('#btcDo').trigger('click');
                });
                // the other actions of this stage (return, hold, document received, refund...) in a small form above the bar
                $('#btcCaseBody [data-wsother]').on('click', function () {
                    const a = $(this).data('wsother');
                    $('#wsOtherForm').html(actionForm(a, d) + `<div class="col-12"><input type="hidden" name="action" value="${a}"><button type="button" class="btn btn-sm btn-primary" id="wsOtherDo">${LABEL[a] || a}</button> <button type="button" class="btn btn-sm btn-link" onclick="$('#wsOther').hide()">Cancel</button></div>`);
                    $('#wsOther').show();
                    $('#wsOtherDo').on('click', function () {
                        if (!checkAmounts($('#wsOtherForm'))) return;
                        $.ajax({url: '{{ url('btc/case') }}/' + c.id + '/act', method: 'POST', data: new FormData($('#wsOtherForm')[0]), processData: false, contentType: false, headers: {'X-CSRF-TOKEN': CSRF}})
                            .done(r => { Swal.fire('Done', r.message, 'success'); openCase(c.id); $(document).trigger('btc:changed'); })
                            .fail(x => Swal.fire('Not done', (x.responseJSON && x.responseJSON.message) || 'Error', 'warning'));
                    });
                });
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('btcCaseModal')).show();
        });
    }
    window.BtcCase = {open: openCase};
});
</script>
@endpush
