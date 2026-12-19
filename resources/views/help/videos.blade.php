{{-- HELP-01 (17 Dec 2026, testing point 127): help & training videos, grouped by role --}}
@extends('layouts.app')

@section('content')
    <div class="col-md-12 h-100 p-3 mt-5">
        <div class="row card mt-2">
            <div class="col-lg-12 shadow p-3">
                <h5 class="mb-1">Help videos</h5>
                <p class="text-muted small mb-3">Short videos showing each Xeasy screen step by step (Hindi voice, English captions). You see the videos for the screens you can open. The <i class="ri-question-line"></i> button at the top of any screen shows the videos for that screen.</p>

                @if (empty($groups))
                    <div class="alert alert-light border">No help videos yet.</div>
                @else
                    {{-- HELP-SEARCH-01 (point 166): search across every help video, all groups --}}
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3" role="search">
                        <div class="input-group input-group-sm" style="max-width:420px">
                            <span class="input-group-text"><i class="ri-search-line"></i></span>
                            <input type="search" class="form-control" id="helpSearch" placeholder="Search help: e.g. odometer, advance, BTC, approve" aria-label="Search help videos" autocomplete="off">
                        </div>
                        <span class="small text-muted" id="helpSearchCount" aria-live="polite"></span>
                    </div>
                    <div class="alert alert-light border small d-none" id="helpSearchNone">No help video matches. Try another word, or <a href="javascript:void(0)" id="helpSearchClear">clear the search</a>.</div>
                    <ul class="nav nav-pills mb-3 flex-wrap gap-1" role="tablist" id="helpTabs">
                        @foreach ($groups as $key => $g)
                            <li class="nav-item" role="presentation">
                                <button class="nav-link py-1 px-3 @if ($loop->first) active @endif" data-bs-toggle="pill" data-bs-target="#help-{{ $key }}" type="button" role="tab" aria-controls="help-{{ $key }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}">
                                    <i class="{{ $g['icon'] }} me-1"></i>{{ $g['title'] }} <span class="badge bg-light text-dark ms-1">{{ count($g['videos']) }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                    <div class="tab-content">
                        @foreach ($groups as $key => $g)
                            <div class="tab-pane fade @if ($loop->first) show active @endif" id="help-{{ $key }}" role="tabpanel">
                                <p class="small text-muted mb-2">{{ $g['intro'] }}</p>
                                <div class="row g-3">
                                    @foreach ($g['videos'] as $v)
                                        <div class="col-sm-6 col-lg-4 col-xxl-3 help-card" data-search="{{ \Illuminate\Support\Str::lower($g['title'].' '.$v['title'].' '.$v['summary'].' '.($v['platform'] === 'app' ? 'mobile app' : 'web')) }}">
                                            <div class="border rounded h-100 d-flex flex-column">
                                                @if ($v['ready'])
                                                    <button type="button" class="btn p-0 border-0 position-relative help-video-open" data-video="{{ $v['id'] }}" data-url="{{ $v['url'] }}" data-poster="{{ $v['poster'] ?? '' }}" data-title="{{ $v['title'] }}" aria-label="Play: {{ $v['title'] }}">
                                                        @if ($v['poster'])
                                                            <img src="{{ $v['poster'] }}" alt="" class="w-100 rounded-top" style="aspect-ratio:16/9;object-fit:cover" loading="lazy">
                                                        @else
                                                            <div class="w-100 rounded-top bg-light" style="aspect-ratio:16/9"></div>
                                                        @endif
                                                        <span class="position-absolute top-50 start-50 translate-middle bg-dark bg-opacity-75 text-white rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px"><i class="ri-play-fill fs-24"></i></span>
                                                    </button>
                                                @else
                                                    <div class="w-100 rounded-top bg-light d-flex align-items-center justify-content-center text-muted small" style="aspect-ratio:16/9">Coming soon</div>
                                                @endif
                                                <div class="p-2 flex-grow-1">
                                                    <div class="fw-semibold small">{{ $v['title'] }}</div>
                                                    <div class="text-muted small">{{ $v['summary'] }}</div>
                                                </div>
                                                <div class="px-2 pb-2 small text-muted d-flex gap-2">
                                                    <span>{{ $v['platform'] === 'app' ? 'Mobile app' : 'Web' }}</span>
                                                    @if ($v['minutes'])<span>{{ $v['minutes'] }} min</span>@endif
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
    @include('help.player')
    <script>
        // HELP-SEARCH-01: typing shows matching videos from every group at once; clearing goes back to the tabs
        document.addEventListener('DOMContentLoaded', function () {
            var box = document.getElementById('helpSearch');
            if (!box) { return; }
            var tabs = document.getElementById('helpTabs'), panes = document.querySelectorAll('.tab-content > .tab-pane'),
                cards = document.querySelectorAll('.help-card'), none = document.getElementById('helpSearchNone'), count = document.getElementById('helpSearchCount');
            var run = function () {
                var words = box.value.toLowerCase().trim().split(/\s+/).filter(Boolean), shown = 0;
                if (!words.length) {
                    tabs.classList.remove('d-none'); none.classList.add('d-none'); count.textContent = '';
                    panes.forEach(function (p) { p.style.display = ''; p.querySelectorAll('p.small').forEach(function (x) { x.style.display = ''; }); });
                    cards.forEach(function (c) { c.style.display = ''; });
                    return;
                }
                tabs.classList.add('d-none');
                panes.forEach(function (p) {
                    var any = 0;
                    p.querySelectorAll('.help-card').forEach(function (c) {
                        var hit = words.every(function (w) { return c.dataset.search.indexOf(w) !== -1; });
                        c.style.display = hit ? '' : 'none'; if (hit) { any++; }
                    });
                    p.style.display = any ? 'block' : 'none'; p.classList.add('show'); shown += any;
                    p.querySelectorAll('p.small').forEach(function (x) { x.style.display = 'none'; });
                });
                none.classList.toggle('d-none', shown > 0);
                count.textContent = shown ? shown + ' video' + (shown === 1 ? '' : 's') + ' found' : '';
            };
            box.addEventListener('input', run);
            document.getElementById('helpSearchClear').addEventListener('click', function () { box.value = ''; run(); box.focus(); });
        });
    </script>
    @if ($open !== '')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var b = document.querySelector('.help-video-open[data-video="{{ e($open) }}"]');
                if (b) {
                    var pane = b.closest('.tab-pane');
                    if (pane && window.bootstrap) {
                        var tab = document.querySelector('[data-bs-target="#' + pane.id + '"]');
                        if (tab) { bootstrap.Tab.getOrCreateInstance(tab).show(); }
                    }
                    b.click();
                }
            });
        </script>
    @endif
@endsection
