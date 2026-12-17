{{-- AMOUNT-ORIG-01 (17 Dec 2026, testing point 133): claims whose Filled Amount was changed at punching --}}
@extends('layouts.app')

@section('content')
    <div class="col-md-12 h-100 p-3 mt-5">
        <div class="row card mt-2">
            <div class="col-lg-12 shadow p-3">
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="mb-1">Amount changed at punching</h5>
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('punch.change.report') }}">All punching changes</a>
                </div>
                <p class="text-muted small mb-2">Claims whose amount the data team changed while punching and that now differ from what the employee uploaded. The uploaded amount stays on the claim for reference. Newest change first.</p>
                <form method="get" class="row g-2 mb-2">
                    <div class="col-md-2"><input type="date" name="from" value="{{ $from }}" class="form-control form-control-sm" aria-label="From"></div>
                    <div class="col-md-2"><input type="date" name="to" value="{{ $to }}" class="form-control form-control-sm" aria-label="To"></div>
                    <div class="col-md-3"><input type="text" name="emp" value="{{ request('emp') }}" class="form-control form-control-sm" placeholder="Emp code or name" aria-label="Emp code or name"></div>
                    <div class="col-md-3 d-flex gap-2">
                        <button class="btn btn-sm btn-primary">Show</button>
                        <a class="btn btn-sm btn-success" href="{{ route('punch.amount.changes.export', request()->query()) }}"><i class="ri-file-excel-2-line"></i> Excel</a>
                    </div>
                </form>
                @php
                    $tOrig = array_sum(array_column($rows, 'original'));
                    $tNow = array_sum(array_column($rows, 'revised'));
                @endphp
                <div class="small text-muted mb-1">{{ number_format(count($rows)) }} claims · uploaded ₹{{ number_format($tOrig, 2) }} · punched ₹{{ number_format($tNow, 2) }} · difference ₹{{ number_format($tNow - $tOrig, 2) }}</div>
                <div class="table-responsive" style="max-height:70vh">
                    <table class="table table-sm table-bordered small mb-1">
                        <thead class="table-light" style="position:sticky;top:0">
                            <tr><th>Modified on</th><th>Emp code</th><th>Employee</th><th>ExpId</th><th>Head</th><th>Month</th><th>Bill date</th>
                                <th class="text-end">Uploaded (employee)</th><th class="text-end">Punched (now)</th><th class="text-end">Difference</th>
                                <th>Reason / punching remark</th><th>Modified by</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($rows as $r)
                                <tr>
                                    <td class="text-nowrap">{{ $r['at'] ? \Carbon\Carbon::parse($r['at'])->format('d-m-Y H:i') : '' }}</td>
                                    <td>{{ $r['emp_code'] }}</td>
                                    <td>{{ $r['emp_name'] }}</td>
                                    <td>{{ $r['exp_id'] }}</td>
                                    <td>{{ $r['head'] }}</td>
                                    <td>{{ $r['month'] }}</td>
                                    <td class="text-nowrap">{{ $r['bill_date'] ? \Carbon\Carbon::parse($r['bill_date'])->format('d-m-Y') : '' }}</td>
                                    <td class="text-end">{{ number_format($r['original'], 2) }}</td>
                                    <td class="text-end">{{ number_format($r['revised'], 2) }}</td>
                                    <td class="text-end {{ $r['difference'] < 0 ? 'text-danger' : 'text-success' }}">{{ number_format($r['difference'], 2) }}</td>
                                    <td>{{ $r['remark'] }}</td>
                                    <td>{{ $r['by'] }}@if ($r['times'] > 1) <span class="text-muted">({{ $r['times'] }} changes)</span>@endif</td>
                                </tr>
                            @empty
                                <tr><td colspan="12" class="text-center text-muted">No claim had its amount changed at punching in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <x-report-stamp />
            </div>
        </div>
    </div>
@endsection
