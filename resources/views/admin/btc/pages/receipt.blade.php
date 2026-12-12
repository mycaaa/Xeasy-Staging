{{-- BTC-96-01 (12 Dec 2026, testing point 96 / 75): Receipt Confirmation - Finance confirms the scanned bills DMS handed over --}}
@extends('layouts.app')
@section('content')
<div class="page-content"><div class="container-fluid xe-screen btc-ui">
    @include('admin.btc.pages._nav', ['title' => $title, 'icon' => $icon, 'sub' => $sub])
    @if (! empty($pick) && $rows->count())
        <form method="post" action="{{ route('btc.receipt.confirm') }}" id="paForm" class="d-flex flex-wrap gap-2 align-items-end mb-2">@csrf
            <div><label class="form-label small mb-1" for="rcRemark">Remark (optional)</label><input id="rcRemark" name="remark" maxlength="500" class="form-control form-control-sm"></div>
            <button class="xe-btn xe-btn-blue" id="paGo" disabled><i class="ri-checkbox-circle-line"></i> Confirm receipt of ticked bills</button>
            <span class="small text-muted">A bill of a BTC request is then read for the Punch Screen; a bill with no request waits on the Punch Screen for its type.</span>
        </form>
    @endif
    @include('admin.btc.pages._queue-table')
</div></div>
@include('admin.btc._casewin')
@endsection
@push('scripts')
<script>
$(function () {
    $(document).on('click', '[data-open]', function (e) { e.stopPropagation(); window.BtcCase.open($(this).data('open')); });
    $(document).on('btc:changed', function () { $('#btcCaseModal').one('hidden.bs.modal', () => location.reload()); });
    const sync = () => { const n = $('.qt-pick:checked').length; $('#paGo').prop('disabled', !n).html('<i class="ri-checkbox-circle-line"></i> Confirm receipt of ' + (n ? n + ' ticked bill' + (n > 1 ? 's' : '') : 'ticked bills')); };
    $('#qtAll').on('change', function () { $('.qt-pick').prop('checked', this.checked); sync(); });
    $(document).on('change', '.qt-pick', sync);
    $('#paForm').on('submit', function () { $('#paGo').prop('disabled', true).text('Confirming…'); });
});
</script>
@endpush
