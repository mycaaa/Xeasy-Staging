{{-- Point 96 section 24 (15 Dec 2026): Focus export history - the downloaded Focus import files (newest first), the
     bills in each with their accounting status (generated / exported / posted / failed / reversed). A download is never
     taken as posting: Finance confirms posting here. Download again keeps the same DocNos. --}}
@extends('layouts.app')
@section('content')
@php
    $inr = fn ($n) => number_format((float) $n, 2);
    $tone = ['generated' => 'secondary', 'exported' => 'info', 'posted' => 'success', 'failed' => 'danger', 'reversed' => 'warning'];
    $kinds = ['jv' => 'Vendor JV', 'ejv' => 'Employee JV', 'bank' => 'Bank payment', 'day' => 'Day file (vendor + employee JV)'];
@endphp
<div class="page-content"><div class="container-fluid xe-screen btc-ui">
    @include('admin.btc.pages._nav', ['title' => $title, 'icon' => $icon, 'sub' => $sub])
    <section class="xe-section mb-2"><div class="p-2 px-3 d-flex flex-wrap gap-2 align-items-center small">
        <span class="fw-semibold me-1">Bills with a Focus DocNo:</span>
        @foreach ($focusStatuses as $k => $l)
            <span class="badge bg-{{ $tone[$k] }} bg-opacity-75">{{ $l }}: {{ (int) ($counts[$k] ?? 0) }}</span>
        @endforeach
        <span class="text-muted ms-2">A downloaded file makes its bills "exported"; mark them posted once they are in Focus. A failed bill is corrected and downloaded again with the same DocNo.</span>
    </div></section>
    @forelse ($batches as $b)
        @php $ids = (array) json_decode((string) $b->case_ids, true); @endphp
        <section class="xe-section mb-2">
            <div class="p-2 px-3 border-bottom d-flex flex-wrap gap-3 align-items-center">
                <div><span class="fw-semibold">Batch {{ $b->id }}</span> · {{ $kinds[$b->kind] ?? $b->kind }}@if ($b->redownload) <span class="badge bg-light text-dark border">downloaded again</span>@endif</div>
                <div class="small text-muted">{{ \Carbon\Carbon::parse($b->created_at)->format('d-m-Y H:i') }} by {{ $b->created_by_name }} · {{ $b->file_name }}</div>
                <div class="small">{{ $b->cases_count }} bill{{ $b->cases_count == 1 ? '' : 's' }} · {{ $b->rows_count }} rows · ₹{{ $inr($b->amount) }}</div>
                @if ($ids && $b->kind !== 'bank')
                    <a class="xe-btn xe-btn-plain ms-auto" href="{{ route('btc.treasury.focus', ['jv', 'ids' => implode(',', $ids)]) }}"><i class="ri-download-2-line"></i> Download again (same DocNos)</a>
                @endif
            </div>
            <form method="post" action="{{ route('btc.focus.status') }}" class="p-2 px-3">@csrf
                <table class="table table-sm table-bordered small mb-2">
                    <thead class="table-light"><tr>@if ($canMark)<th style="width:2rem"><input type="checkbox" class="fbAll"></th>@endif<th>BTC ID</th><th>Vendor JV / Employee JV</th><th>Vendor · bill</th><th>Employee</th><th class="text-end">Amount ₹</th><th>Accounting status</th></tr></thead>
                    <tbody>
                    @foreach ($ids as $cid)
                        @php $c = $cases[$cid] ?? null; @endphp
                        @if ($c)
                            <tr>
                                @if ($canMark)<td><input type="checkbox" name="ids[]" value="{{ $c->id }}" class="fbTick"></td>@endif
                                <td><a href="#" onclick="window.BtcCase && BtcCase.open({{ $c->id }}); return false;">{{ $c->case_no }}</a></td>
                                <td>{{ $c->focus_jv_doc }}@if ($c->focus_ejv_doc)<div class="text-muted">{{ $c->focus_ejv_doc }}</div>@endif</td>
                                <td>{{ $c->vendor_name }} · {{ $c->bill_no }}</td>
                                <td>{{ trim($c->emp_code.' '.$c->emp_name) }}</td>
                                <td class="text-end">{{ $inr($c->bill_amount) }}</td>
                                <td><span class="badge bg-{{ $tone[$c->focus_status ?: 'generated'] ?? 'secondary' }}">{{ $focusStatuses[$c->focus_status ?: 'generated'] ?? $c->focus_status }}</span>
                                    @if ($c->focus_status_at)<div class="text-muted">{{ \Carbon\Carbon::parse($c->focus_status_at)->format('d-m-Y H:i') }} {{ $c->focus_status_by }}</div>@endif
                                    @if ($c->focus_status_note)<div>{{ $c->focus_status_note }}</div>@endif</td>
                            </tr>
                        @endif
                    @endforeach
                    </tbody>
                </table>
                @if ($canMark)
                    <div class="d-flex flex-wrap gap-2 align-items-end">
                        <div><label class="form-label small mb-1">Mark the ticked bills</label>
                            <select name="status" class="form-select form-select-sm"><option value="posted">Posted in Focus</option><option value="failed">Failed in Focus (give the reason)</option><option value="reversed">Reversed in Focus (give the reason)</option></select></div>
                        <div class="flex-grow-1" style="max-width:420px"><label class="form-label small mb-1">Reason / Focus reference</label><input name="note" maxlength="500" class="form-control form-control-sm"></div>
                        <button class="xe-btn xe-btn-blue">Save</button>
                    </div>
                @endif
            </form>
        </section>
    @empty
        <div class="alert alert-light border small">No Focus import file downloaded yet. Files are kept here from 15 Dec 2026 (DB update 0050).</div>
    @endforelse
    {{ $batches->links() }}
</div></div>
@include('admin.btc._casewin')
<script>
    document.querySelectorAll('.fbAll').forEach(a => a.addEventListener('change', () => a.closest('table').querySelectorAll('.fbTick').forEach(t => t.checked = a.checked)));
</script>
@endsection
