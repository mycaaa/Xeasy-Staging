@extends('layouts.app')

@section('content')
{{-- 7 Dec 2026 (point 73): slowest screens and app requests in real use (from storage/logs/slow-requests.log) --}}
<div class="page-content">
    <div class="container-fluid">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white d-flex flex-wrap align-items-center gap-2">
                <h5 class="mb-0 me-auto"><i class="ri-timer-line me-1"></i> Slow requests</h5>
                <form method="get" class="d-flex gap-2">
                    <select class="form-select form-select-sm" name="only" aria-label="Which requests">
                        <option value="" @selected($only === '')>App and web</option>
                        <option value="app" @selected($only === 'app')>App only</option>
                        <option value="web" @selected($only === 'web')>Web only</option>
                    </select>
                    <select class="form-select form-select-sm" name="days" aria-label="Period">
                        @foreach ([1, 2, 7, 30] as $d)
                            <option value="{{ $d }}" @selected($days === $d)>Last {{ $d }} {{ $d === 1 ? 'day' : 'days' }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-sm btn-primary">Show</button>
                </form>
            </div>
            <div class="card-body p-0">
                <p class="text-muted small px-3 pt-3 mb-2">Requests that took over {{ number_format($slowMs) }} ms, grouped and ordered by total time people waited. SQL text only, no values.</p>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0" id="slowTbl">
                        <thead class="table-light"><tr><th>Screen / app request</th><th class="text-end">Slow hits</th><th class="text-end">Avg ms</th><th class="text-end">Max ms</th><th class="text-end">Database</th><th class="text-end">Max queries</th><th>Last</th><th>Slowest query</th></tr></thead>
                        <tbody>
                        @forelse ($rows as $r)
                            <tr>
                                <td class="small" style="word-break:break-all">@if ($r['app'])<span class="badge bg-info-subtle text-info me-1">App</span>@endif{{ $r['key'] }}</td>
                                <td class="text-end small">{{ $r['n'] }}</td>
                                <td class="text-end small">{{ number_format(intdiv($r['sum'], max(1, $r['n']))) }}</td>
                                <td class="text-end small">{{ number_format($r['max']) }}</td>
                                <td class="text-end small">{{ (int) round(100 * $r['db'] / max(1, $r['sum'])) }}%</td>
                                <td class="text-end small">{{ $r['q'] }}</td>
                                <td class="small text-nowrap">{{ $r['last'] }}</td>
                                <td class="small text-muted" style="word-break:break-word;max-width:420px">@if ($r['sqlms']){{ $r['sqlms'] }} ms {{ $r['sql'] }}@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="text-center text-muted py-4">No slow requests in this period.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
