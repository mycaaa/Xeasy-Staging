{{-- BTC-CONF-01 (17 Nov 2026): BTC Settings - controls, Focus ledgers, TDS defaults, Nova matching --}}
@extends('layouts.app')
@section('content')
<div class="page-content"><div class="container-fluid xe-screen btc-ui">
    @include('admin.btc.pages._nav', ['title' => 'BTC Settings', 'icon' => 'ri-settings-3-line',
        'sub' => 'Values Finance may change without a program change. Every change is logged below.'])
    @if (session('success'))<div class="alert alert-success py-2">{{ session('success') }}</div>@endif
    @if (session('error'))<div class="alert alert-danger py-2">{{ session('error') }}</div>@endif

    <form method="post" action="{{ route('btc.settings.save') }}">@csrf
        @foreach (collect($fields)->groupBy(fn ($f) => $f[2], true) as $group => $items)
            <section class="xe-section mb-3">
                <div class="xe-section-hdr"><span class="xe-section-title">{{ $group }}</span></div>
                @if ($group === 'Narration templates')
                    <div class="px-3 pt-2 small text-muted">Placeholders: @foreach ($narrationFields as $nf)<code>{{ '{'.$nf.'}' }}</code> @endforeach. Example: <code>Being {mode} of {employees} stay in {vendor}[, {vendor_state}][ in room no. {room}] from Dt.- {from} to dt.- {to} vide bill no.- {invoice_no} dt.-{invoice_date}[ For The Purpose of {purpose}][ {tds_advance}]</code></div>
                @endif
                <div class="xe-section-body"><div class="row g-2">
                    @foreach ($items as $k => [$label, $type, $g, $help])
                        @php($name = str_replace('.', '__', $k))
                        <div class="col-md-6">
                            @if ($type === 'bool')
                                <label class="form-check mt-2"><input type="checkbox" class="form-check-input" name="{{ $name }}" value="1" @checked($values[$k])> {{ $label }}</label>
                            @else
                                <label class="form-label small mb-1" for="s_{{ $name }}">{{ $label }}</label>
                                @if ($type === 'users')
                                    @php($picked = array_filter(array_map('intval', explode(',', (string) $values[$k]))))
                                    <div class="border rounded p-2" style="max-height:160px;overflow:auto">
                                        @forelse ($bookingAdmins as $ba)
                                            <label class="form-check small mb-1"><input type="checkbox" class="form-check-input" name="{{ $name }}[]" value="{{ $ba->id }}" @checked(in_array((int) $ba->id, $picked, true))> {{ $ba->name }}</label>
                                        @empty
                                            <div class="small text-muted">Nobody has the Admin Booking Queue right yet (BTC Roles &amp; Access).</div>
                                        @endforelse
                                    </div>
                                @elseif ($type === 'template')
                                    <textarea class="form-control form-control-sm" id="s_{{ $name }}" name="{{ $name }}" rows="3" maxlength="600">{{ $values[$k] }}</textarea>
                                    @if (! empty($previews[$k]))<div class="form-text"><b>Now on the latest bill</b> {{ $previews[$k] }}</div>@endif
                                @elseif ($type === 'nature')
                                    <select class="form-select form-select-sm" id="s_{{ $name }}" name="{{ $name }}">@foreach ($natures as $nk => $nl)<option value="{{ $nk }}" @selected($values[$k] === $nk)>{{ $nl }}</option>@endforeach</select>
                                @else
                                    <input class="form-control form-control-sm" id="s_{{ $name }}" name="{{ $name }}" type="{{ $type === 'int' ? 'number' : 'text' }}" @if ($type === 'int') min="0" @endif value="{{ $values[$k] }}">
                                @endif
                            @endif
                            @if ($help)<div class="form-text">{{ $help }}</div>@endif
                        </div>
                    @endforeach
                </div></div>
            </section>
        @endforeach
        <button class="xe-btn xe-btn-blue mb-3"><i class="ri-save-line"></i>Save settings</button>
    </form>

    {{-- BTC-VENDOR-CORE-01 (20 Nov 2026, BTC requirement item 29): vendor list from the core application --}}
    @php($cv = \App\Services\Btc\CoreVendors::ready() ? \Illuminate\Support\Facades\DB::table('btc_core_vendors')->selectRaw('SUM(active = 1) n, MAX(synced_at) at')->first() : null)
    <section class="xe-section mb-3">
        <div class="xe-section-hdr"><span class="xe-section-title">Vendor list (core application)</span></div>
        <div class="xe-section-body d-flex flex-wrap gap-3 align-items-center">
            <div class="small">
                @if (! $cv)Run the BTC database update first.
                @elseif ((int) $cv->n === 0)Not synced yet - the forms still use the old vendor list.
                @else{{ number_format((int) $cv->n) }} active vendors, last synced {{ \Illuminate\Support\Carbon::parse($cv->at)->format('d-m-Y H:i') }}. Synced every day at 06:10.@endif
                @if (config('btc.core_vendors.key') === '')<div class="text-danger">The API key is not set: add BTC_CORE_VENDOR_KEY to the server's .env.</div>@endif
            </div>
            <form method="post" action="{{ route('btc.settings.vendors-sync') }}">@csrf<button class="xe-btn xe-btn-plain"><i class="ri-refresh-line"></i>Sync vendors now</button></form>
        </div>
    </section>

    {{-- BTC-FOCUS-02 (20 Nov 2026, "Decision for You" 7): Focus ledger / sub ledger codes, kept through Excel --}}
    @php($fl = \App\Services\Btc\FocusLedgers::ready() ? \Illuminate\Support\Facades\DB::table('btc_focus_ledgers')->selectRaw('COUNT(*) n, MAX(updated_at) at')->first() : null)
    <section class="xe-section mb-3">
        <div class="xe-section-hdr"><span class="xe-section-title">Focus ledgers (for the JV export)</span></div>
        <div class="xe-section-body">
            <div class="small mb-2">
                @if (! $fl)Run the BTC database update first.
                @else{{ (int) $fl->n }} ledger rows, last changed {{ $fl->at ? \Illuminate\Support\Carbon::parse($fl->at)->format('d-m-Y H:i') : '-' }}.@endif
                Download the file, change or add rows (VNR and VVNR codes side by side; meeting and training rows by Type of Activity), and upload it. The upload replaces all rows; the file before the change is kept.
            </div>
            @if (session('focus_errors'))<div class="alert alert-danger py-2 small mb-2"><ul class="mb-0">@foreach (session('focus_errors') as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <a class="xe-btn xe-btn-green" href="{{ route('btc.settings.focus-ledgers') }}"><i class="ri-file-excel-2-line"></i>Download current ledgers (Excel)</a>
                @can('btc.configure')
                    <form method="post" action="{{ route('btc.settings.focus-ledgers.upload') }}" enctype="multipart/form-data" class="d-flex gap-2 align-items-center">@csrf
                        <label class="small mb-0" for="flFile">Upload changed file</label>
                        <input id="flFile" type="file" name="file" accept=".xlsx,.xls" required class="form-control form-control-sm" style="max-width:260px">
                        <button class="xe-btn xe-btn-blue"><i class="ri-upload-2-line"></i>Upload</button>
                    </form>
                @endcan
            </div>
        </div>
    </section>

    <section class="xe-section">
        <div class="xe-section-hdr"><span class="xe-section-title">Change history</span></div>
        <div class="table-responsive"><table class="table table-sm mb-0" data-pager>
            <thead><tr><th>When</th><th>By</th><th>Setting</th><th>From</th><th>To</th></tr></thead>
            <tbody>
            @forelse ($logs as $l)
                <tr><td class="text-nowrap">{{ substr((string) $l->created_at, 0, 16) }}</td><td>{{ $l->user_name }}</td><td>{{ $fields[$l->key][0] ?? $l->key }}</td><td>{{ $l->old_value }}</td><td>{{ $l->new_value }}</td></tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-3">No changes yet.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</div></div>
@endsection
