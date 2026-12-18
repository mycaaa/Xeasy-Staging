{{-- BTC-REVIEW-01 (1 Dec 2026, testing point 60): the reporting manager's Review window for a BTC request waiting for
     their approval (My Approvals > Review). Request details, documents, process history and comments in tabs; the
     approval buttons stay at the bottom. Same data and actions as before (btc/case/{id} and btc/case/{id}/act). --}}
<style>
    #btcReviewModal .modal-content { border-radius: 14px; overflow: hidden; font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif; }   /* the BTC screens' font (the page body is serif) */
    #btcReviewModal h5, #btcReviewModal h6, #btcReviewModal .btn, #btcReviewModal button { font-family: inherit; }
    #btcReviewModal .rv-approve { background: #15648C; border-color: #15648C; color: #fff; font-weight: 600; }
    #btcReviewModal .rv-approve:hover, #btcReviewModal .rv-approve:focus { background: #0f4f70; border-color: #0f4f70; color: #fff; }
    #btcReviewModal .rv-head { display: flex; align-items: center; gap: 10px; padding: 12px 18px; border-bottom: 1px solid #e8edf3; background: #fff; }
    #btcReviewModal .rv-head h5 { margin: 0; font-size: 1.02rem; font-weight: 700; color: #0f2a3d; font-variant-numeric: tabular-nums; }
    #btcReviewModal .rv-status { border-radius: 999px; padding: 3px 10px; font-size: .74rem; font-weight: 600; background: #fff4d6; color: #92400e; border: 1px solid #fde68a; }
    #btcReviewModal .rv-tabs { display: flex; gap: 2px; padding: 0 18px; border-bottom: 1px solid #e8edf3; background: #fbfcfe; }
    #btcReviewModal .rv-tabs button { border: 0; background: none; padding: 10px 12px; font-size: .82rem; font-weight: 600; color: #64748b; border-bottom: 2px solid transparent; }
    #btcReviewModal .rv-tabs button.active { color: #15648C; border-bottom-color: #15648C; }
    #btcReviewModal .rv-tabs .n { display: inline-block; min-width: 18px; padding: 0 5px; margin-left: 4px; border-radius: 9px; background: #e2e8f0; color: #334155; font-size: .7rem; }
    #btcReviewModal .modal-body { background: #f6f8fb; padding: 14px 18px; }
    #btcReviewModal .rv-strip { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 0; background: #fff; border: 1px solid #e3e9f0; border-radius: 12px; margin-bottom: 12px; }
    #btcReviewModal .rv-strip > div { padding: 10px 14px; border-right: 1px solid #eef2f6; min-width: 0; }
    #btcReviewModal .rv-strip > div:last-child { border-right: 0; }
    #btcReviewModal .rv-k { display: block; font-size: .68rem; color: #64748b; margin-bottom: 3px; }
    #btcReviewModal .rv-v { font-size: .86rem; font-weight: 600; color: #0f172a; overflow-wrap: anywhere; }
    #btcReviewModal .rv-v.num { font-variant-numeric: tabular-nums; }
    #btcReviewModal .rv-card { background: #fff; border: 1px solid #e3e9f0; border-radius: 12px; margin-bottom: 12px; }
    #btcReviewModal .rv-card > h6 { margin: 0; padding: 10px 14px; font-size: .82rem; font-weight: 700; color: #1e293b; border-bottom: 1px solid #eef2f6; display: flex; align-items: center; gap: 6px; }
    #btcReviewModal .rv-card > h6 i { color: #15648C; }
    #btcReviewModal .rv-card .rv-in { padding: 10px 14px; }
    #btcReviewModal dl.rv-kv { display: grid; grid-template-columns: 11rem 1fr; gap: 6px 12px; margin: 0; font-size: .82rem; }
    #btcReviewModal dl.rv-kv dt { font-weight: 500; color: #64748b; }
    #btcReviewModal dl.rv-kv dd { margin: 0; color: #0f172a; overflow-wrap: anywhere; }
    #btcReviewModal .rv-ppl { width: 100%; font-size: .8rem; }
    #btcReviewModal .rv-ppl th { font-weight: 600; color: #475569; background: #f8fafc; padding: 6px 8px; border-bottom: 1px solid #e8edf3; }
    #btcReviewModal .rv-ppl td { padding: 6px 8px; border-bottom: 1px solid #f1f5f9; }
    #btcReviewModal .rv-money { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    #btcReviewModal .rv-money > div { border: 1px solid #e3e9f0; border-radius: 10px; padding: 10px 12px; background: #fbfcfe; }
    #btcReviewModal .rv-money b { display: block; font-size: 1.15rem; font-variant-numeric: tabular-nums; color: #0f172a; }
    #btcReviewModal .rv-money .rv-none { font-size: .85rem; color: #94a3b8; font-weight: 500; }
    #btcReviewModal .rv-foot { display: flex; align-items: center; gap: 8px; padding: 10px 18px; border-top: 1px solid #e8edf3; background: #fff; }
    #btcReviewModal .rv-foot .ms-auto { margin-left: auto; }
    #btcReviewModal .rv-log { border-left: 2px solid #c7d2fe; padding: 2px 10px; margin-bottom: 8px; font-size: .8rem; }
    #btcReviewModal .rv-log .t { color: #64748b; font-size: .74rem; }
    #btcReviewModal .rv-note { font-size: .78rem; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: 8px; padding: 6px 10px; margin-bottom: 10px; }
    @media (max-width: 991px) { #btcReviewModal .rv-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); } #btcReviewModal .rv-strip > div { border-bottom: 1px solid #eef2f6; } }
</style>
<div class="modal fade" id="btcReviewModal" tabindex="-1" aria-labelledby="btcRvTitle">
    <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
        <div class="rv-head"><h5 id="btcRvTitle">BTC request</h5><span class="rv-status" id="btcRvStatus"></span>
            <button type="button" class="btn-close ms-auto" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="rv-tabs" role="tablist">
            <button type="button" class="active" data-rv="details" role="tab">Request details</button>
            <button type="button" data-rv="docs" role="tab">Documents <span class="n" id="btcRvDocN">0</span></button>
            <button type="button" data-rv="history" role="tab">Process history</button>
            <button type="button" data-rv="comments" role="tab">Comments <span class="n" id="btcRvComN">0</span></button>
        </div>
        <div class="modal-body" id="btcRvBody"></div>
        <div class="rv-foot" id="btcRvFoot"></div>
    </div></div>
</div>
@push('scripts')
<script>
$(function () {
    const CSRF = $('meta[name="csrf-token"]').attr('content');
    const esc = s => $('<div>').text(s ?? '').html();
    const inr = v => Number(v).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const d10 = s => s ? String(s).substring(0, 10).split('-').reverse().join('-') : '';
    const BOOKING_TYPES = @json((array) config('btc.booking_types', []));
    const BOOKING_TYPE_CATS = @json((array) config('btc.booking_type_categories', ['air']));
    const RT = {admin_booking: ['btc-rt btc-rt--book', 'ri-calendar-check-line'], employee_advance: ['btc-rt btc-rt--adv', 'ri-wallet-3-line']};
    let cur = null, data = null;

    const money = (v, entered) => v === null || v === undefined ? `<span class="rv-none">${entered ? '₹0.00' : 'Not entered'}</span>` : '₹' + inr(v);
    const kv = (k, v) => v ? `<dt>${esc(k)}</dt><dd>${v}</dd>` : '';
    function serviceLabel(c) { return c.category === 'hotel' ? 'Stay period' : (['air', 'train', 'bus', 'vehicle'].includes(c.category) ? 'Travel date(s)' : 'Service period'); }

    function details(d) {
        const c = d.case, r = d.review || {}, rt = RT[r.rtype];
        const svc = (r.service || '—') + (r.nights !== null && r.nights !== undefined ? ` <span class="text-muted fw-normal">(${r.nights} night${r.nights === 1 ? '' : 's'})</span>` : '');
        const strip = `<div class="rv-strip">
            <div><span class="rv-k">Request type</span><span class="rv-v">${rt ? `<span class="${rt[0]}"><i class="${rt[1]}" aria-hidden="true"></i>${esc(r.rtype_label)}</span>` : esc(r.rtype_label)}</span></div>
            <div><span class="rv-k">Expense category</span><span class="rv-v">${esc(d.category_label)}</span></div>
            <div><span class="rv-k">${serviceLabel(c)}</span><span class="rv-v">${svc}</span></div>
            <div><span class="rv-k">Destination / location</span><span class="rv-v">${esc(r.destination) || '—'}</span></div>
            <div><span class="rv-k">Estimated amount</span><span class="rv-v num">${money(r.estimated, r.estimated_entered)}</span></div>
            <div><span class="rv-k">Advance requested</span><span class="rv-v num">${r.rtype === 'employee_advance' ? money(r.advance_req, true) : '<span class="rv-none">Not applicable</span>'}</span></div>
        </div>`;
        const cls = c.status === 'class_approval' ? `<div class="rv-note"><i class="ri-arrow-up-circle-line"></i> Higher class asked by the booking desk: asked <b>${esc(c.travel_class || '')}</b>, proposed <b>${esc(c.proposed_class || '')}</b>${c.class_reason ? ' - ' + esc(c.class_reason) : ''}. Approve or do not approve the higher class.</div>` : '';
        const info = `<div class="rv-card"><h6><i class="ri-information-line"></i>Request information</h6><div class="rv-in"><dl class="rv-kv">
            ${kv('Request raised by', esc(r.raised_by))}${kv('Purpose', esc(c.purpose))}${kv('Department', esc(r.department || c.department_name))}
            ${kv('Reporting manager', esc(d.manager))}${kv('Requested on', esc(r.raised_at))}
            ${kv('Vendor', c.vendor_name ? esc(c.vendor_name) + (c.new_vendor ? ' <span class="text-muted">(new)</span>' : '') : '')}
            ${kv('Employee remarks', esc(c.request_remarks))}</dl></div></div>`;
        // category-specific requirement lines
        const rows = [];
        rows.push(['Service required', esc(d.category_label) + (r.rtype === 'admin_booking' ? ' - booking by the BTC admin' : ' - arranged by the employee')]);
        rows.push(['Number of persons', String(r.pax || (r.persons || []).length || 1)]);
        if (c.travel_from || c.travel_to) rows.push(['Journey', esc([c.travel_from, c.travel_to].filter(Boolean).join(' → ')) + (c.trip_type ? ' · ' + (c.trip_type === 'round_trip' ? 'Round-trip' : 'One-way') : '')]);
        rows.push([serviceLabel(c), svc]);
        if (c.pickup_time) rows.push(['Pickup time', esc(c.pickup_time)]);
        if (c.vehicle_type) rows.push(['Vehicle type', esc(c.vehicle_type)]);
        if (c.booking_for) rows.push(['Booking for', c.booking_for === 'self' ? 'Self' : 'Team + Guest']);
        if (c.travel_class) rows.push(['Travel class', esc(c.travel_class)]);
        if (c.booking_type) rows.push(['Booking type', esc(BOOKING_TYPES[c.booking_type] || c.booking_type)]);
        if (c.pnr) rows.push(['PNR', esc(c.pnr)]);
        if (c.booking_ref) rows.push(['Booking reference', esc(c.booking_ref)]);
        if (c.location && !c.travel_to) rows.push(['Location', esc(c.location)]);
        const svcCard = `<div class="rv-card"><h6><i class="ri-calendar-event-line"></i>Service / booking requirement</h6><div class="rv-in"><dl class="rv-kv">${rows.map(([k, v]) => `<dt>${esc(k)}</dt><dd>${v}</dd>`).join('')}</dl></div></div>`;
        const ppl = r.persons || [];
        const pplCard = `<div class="rv-card"><h6><i class="ri-group-line"></i>Travellers / persons (${ppl.length})</h6><div class="rv-in p-0">${ppl.length
            ? `<table class="rv-ppl"><thead><tr><th style="width:3rem">Sr.</th><th style="width:7rem">Emp code</th><th>Name</th><th>Department</th></tr></thead><tbody>${ppl.map((p, i) => `<tr><td>${i + 1}</td><td>${esc(p.code) || '<span class="text-muted">Guest</span>'}</td><td>${esc(p.name)}</td><td>${esc(p.dept) || '—'}</td></tr>`).join('')}</tbody></table>`
            : '<div class="p-3 small text-muted">No person was named on this request' + (r.pax ? ` (number of persons entered: ${r.pax})` : '') + '.</div>'}
            ${r.pax && ppl.length && r.pax > ppl.length ? `<div class="px-3 py-2 small text-muted border-top">Number of persons entered: ${r.pax}; ${r.pax - ppl.length} not named.</div>` : ''}</div></div>`;
        const finCard = `<div class="rv-card"><h6><i class="ri-money-rupee-circle-line"></i>Financial summary</h6><div class="rv-in"><div class="rv-money">
            <div><span class="rv-k">Estimated amount</span><b>${money(r.estimated, r.estimated_entered)}</b></div>
            <div><span class="rv-k">Advance requested</span><b>${r.rtype === 'employee_advance' ? money(r.advance_req, true) : '<span class="rv-none">Not applicable</span>'}</b></div></div>
            ${(d.overdue_advances || []).length ? `<div class="small text-danger mt-2">Advances not settled on time: ${esc(d.overdue_advances.join(', '))}</div>` : ''}</div></div>`;
        return strip + cls + `<div class="row g-3"><div class="col-lg-6">${info}${svcCard}</div><div class="col-lg-6">${pplCard}${finCard}</div></div>`;
    }
    function docs(d) {
        const f = d.files || [];
        return f.length ? `<div class="rv-card"><div class="rv-in">${f.map(x => `<div class="py-1"><a target="_blank" rel="noopener" href="${x.url}"><i class="ri-file-line"></i> ${esc(x.name)}</a> <span class="text-muted small">${esc(String(x.kind || '').replace('_', ' '))}</span></div>`).join('')}</div></div>`
            : '<div class="text-muted small p-2">No documents attached.</div>';
    }
    function history(d) {
        const l = (d.logs || []).slice().reverse();
        return l.length ? `<div class="rv-card"><div class="rv-in">${l.map(x => `<div class="rv-log"><div class="t">${esc(x.at)} · ${esc(x.by)}</div>${esc(String(x.action || '').replace(/_/g, ' '))} → ${esc(x.to)}</div>`).join('')}</div></div>`
            : '<div class="text-muted small p-2">No history yet.</div>';
    }
    function comments(d) {
        const c = d.case, list = [];
        if (c.request_remarks) list.push({at: (d.review || {}).raised_at, by: (d.review || {}).raised_by + ' (requester)', text: c.request_remarks});
        (d.can_history ? (d.logs || []) : (d.remarks || [])).forEach(x => { if (x.remark) list.push({at: x.at, by: x.by, text: x.remark}); });   // BTC-HIST-01
        return list.length ? `<div class="rv-card"><div class="rv-in">${list.reverse().map(x => `<div class="rv-log"><div class="t">${esc(x.at || '')} · ${esc(x.by || '')}</div>${esc(x.text)}</div>`).join('')}</div></div>`
            : '<div class="text-muted small p-2">No comments yet.</div>';
    }
    function commentCount(d) { return (d.case.request_remarks ? 1 : 0) + (d.can_history ? (d.logs || []) : (d.remarks || [])).filter(x => x.remark).length; }
    function show(which) {
        $('#btcReviewModal .rv-tabs button').removeClass('active').filter(`[data-rv="${which}"]`).addClass('active');
        $('#btcRvBody').html({details, docs, history, comments}[which](data));
    }
    function footer(d) {
        const a = d.actions || [], approve = a.includes('manager_approve') ? 'manager_approve' : (a.includes('class_approve') ? 'class_approve' : null);
        const reject = a.includes('manager_reject') ? 'manager_reject' : (a.includes('class_reject') ? 'class_reject' : null);
        const isClass = approve === 'class_approve';
        // Return for correction: not a step of the manager approval in the BTC flow - kept visible, flagged for confirmation
        return `${approve ? `<button type="button" class="btn btn-sm rv-approve" data-rv-act="${approve}"><i class="ri-check-line"></i> ${isClass ? 'Approve higher class' : 'Approve'}</button>` : ''}
            ${reject ? `<button type="button" class="btn btn-sm btn-outline-danger" data-rv-act="${reject}"><i class="ri-close-line"></i> ${isClass ? 'Do not approve' : 'Reject'}</button>` : ''}
            ${a.includes('manager_return') ? `<button type="button" class="btn btn-sm btn-outline-primary" data-rv-act="manager_return"><i class="ri-arrow-go-back-line"></i> Return for correction</button>` : ''}
            ${!approve && !reject ? '<span class="small text-muted">No approval action is open for you on this request.</span>' : ''}
            <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" data-bs-dismiss="modal">Close</button>`;
    }
    function open(id) {
        cur = id;
        $('#btcRvTitle').text('BTC request'); $('#btcRvStatus').text(''); $('#btcRvBody').html('<div class="text-muted small p-3">Loading…</div>'); $('#btcRvFoot').html('');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('btcReviewModal')).show();
        $.get('{{ url('btc/case') }}/' + id).done(function (d) {
            data = d;
            $('#btcRvTitle').text(d.case.case_no);
            $('#btcRvStatus').text(d.case.status === 'class_approval' ? 'Pending with manager (higher class)' : (d.case.status === 'pending_manager' ? 'Pending with manager' : d.status_label));
            $('#btcRvDocN').text((d.files || []).length); $('#btcRvComN').text(commentCount(d));
            $('#btcReviewModal [data-rv="history"]').toggle(!!d.can_history);   // BTC-HIST-01: Super Admin only
            $('#btcRvFoot').html(footer(d));
            show('details');
        }).fail(x => $('#btcRvBody').html('<div class="text-danger small p-3">' + esc((x.responseJSON && x.responseJSON.message) || 'Could not load the request.') + '</div>'));
    }
    $('#btcReviewModal').on('click', '.rv-tabs button', function () { if (data) show($(this).data('rv')); });
    $('#btcReviewModal').on('click', '[data-rv-act]', function () {
        const act = $(this).data('rv-act'), c = data.case, r = data.review || {};
        const isReject = act === 'manager_reject' || act === 'class_reject', isReturn = act === 'manager_return';
        let html = '';
        if (act === 'manager_approve' && c.route === 'employee_advance' && Number(c.advance_amount) > 0) {
            html += `<label class="form-label small mb-1" for="rvAdv">Advance approved ₹ (requested ₹${inr(c.advance_amount)})</label><input id="rvAdv" type="number" step="0.01" min="0" max="${Number(c.advance_amount)}" class="form-control form-control-sm mb-2" value="${Number(c.advance_amount)}">`;
        }
        if (act === 'manager_approve' && c.route === 'admin_booking' && BOOKING_TYPE_CATS.includes(c.category)) {
            html += `<label class="form-label small mb-1" for="rvBt">Booking type <span class="text-danger">*</span></label><select id="rvBt" class="form-select form-select-sm mb-2"><option value="">— choose —</option>${Object.entries(BOOKING_TYPES).map(([k, l]) => `<option value="${k}" ${c.booking_type === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
        }
        if (isReturn) html += '<div class="small text-muted mb-2">The request goes back to the requester as a draft to correct and submit again; it then comes back to you.</div>';
        html += `<label class="form-label small mb-1" for="rvRemark">${isReturn ? 'What should be corrected <span class="text-danger">*</span>' : 'Remark' + (isReject ? ' <span class="text-danger">*</span> (reason)' : ' (optional)')}</label><textarea id="rvRemark" rows="2" maxlength="500" class="form-control form-control-sm"></textarea>`;
        Swal.fire({title: (isReturn ? 'Return for correction' : (isReject ? (act === 'class_reject' ? 'Do not approve the higher class' : 'Reject') : (act === 'class_approve' ? 'Approve the higher class' : 'Approve'))) + ' ' + c.case_no + '?',
            html: `<div class="text-start">${html}</div>`, showCancelButton: true, confirmButtonText: isReturn ? 'Return for correction' : (isReject ? 'Reject' : 'Approve'), confirmButtonColor: isReject ? '#dc3545' : '#15648C', focusConfirm: false,
            preConfirm: () => {
                const remark = ($('#rvRemark').val() || '').trim();
                if ((isReject || isReturn) && !remark) { Swal.showValidationMessage(isReturn ? 'Write what should be corrected.' : 'Give the reason.'); return false; }
                if ($('#rvBt').length && !$('#rvBt').val()) { Swal.showValidationMessage('Choose the booking type.'); return false; }
                const fd = new FormData(); fd.append('action', act); fd.append('remark', remark);
                if ($('#rvAdv').length) fd.append('advance_approved', $('#rvAdv').val());
                if ($('#rvBt').length) fd.append('booking_type', $('#rvBt').val());
                return $.ajax({url: '{{ url('btc/case') }}/' + cur + '/act', method: 'POST', data: fd, processData: false, contentType: false, headers: {'X-CSRF-TOKEN': CSRF}})
                    .catch(x => { Swal.showValidationMessage((x.responseJSON && x.responseJSON.message) || 'Not done.'); return false; });
            }}).then(res => {
                if (!res.isConfirmed || !res.value) return;
                Swal.fire({icon: 'success', title: res.value.message || 'Done', timer: 1600, showConfirmButton: false});
                bootstrap.Modal.getOrCreateInstance(document.getElementById('btcReviewModal')).hide();
                $(document).trigger('btc:changed');
            });
    });
    window.BtcReview = {open};
});
</script>
@endpush
