{{-- HELP-01: video player used by the Help videos page and the Help button. Any .help-video-open button with data-url / data-title opens it.
     HELP-LOAD-01 (18 Dec 2026): shows the video's picture and a "Loading" sign while it buffers (slow connections showed a black box),
     a message with Try again when it cannot load, and a note when the browser blocks starting with sound. --}}
@once
    <style>
        #helpVideoModal .hv-stage { position: relative; background: #000; min-height: 200px; }
        #helpVideoModal .hv-over { position: absolute; inset: 0; display: none; align-items: center; justify-content: center; flex-direction: column; gap: .5rem; color: #fff; background: rgba(0,0,0,.45); text-align: center; padding: 1rem; pointer-events: none; }
        #helpVideoModal .hv-over.on { display: flex; }
        #helpVideoModal .hv-over .btn { pointer-events: auto; }
    </style>
    <div class="modal fade" id="helpVideoModal" tabindex="-1" aria-labelledby="helpVideoTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header py-2">
                    <h6 class="modal-title" id="helpVideoTitle">Help video</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-0 hv-stage">
                    <video id="helpVideoPlayer" class="w-100 d-block" style="max-height:78vh;aspect-ratio:16/9" controls playsinline preload="metadata"></video>
                    <div class="hv-over" id="helpVideoLoading" role="status" aria-live="polite">
                        <div class="spinner-border" aria-hidden="true"></div>
                        <div class="small" id="helpVideoLoadingText">Loading video…</div>
                    </div>
                    <div class="hv-over" id="helpVideoError" role="alert">
                        <div class="small">This video could not load. Check your internet connection and try again.</div>
                        <button type="button" class="btn btn-sm btn-light" id="helpVideoRetry">Try again</button>
                    </div>
                    <div class="hv-over" id="helpVideoTap">
                        <button type="button" class="btn btn-light" id="helpVideoStart"><i class="ri-play-fill me-1"></i>Play with sound</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
        (function () {
            function el(id) { return document.getElementById(id); }
            var slowTimer = null;
            function show(which) {
                ['helpVideoLoading', 'helpVideoError', 'helpVideoTap'].forEach(function (id) { el(id).classList.toggle('on', id === which); });
                clearTimeout(slowTimer);
                if (which === 'helpVideoLoading') {
                    el('helpVideoLoadingText').textContent = 'Loading video…';
                    slowTimer = setTimeout(function () { el('helpVideoLoadingText').textContent = 'Still loading – your connection seems slow. The video will start as soon as enough of it has arrived.'; }, 6000);
                }
            }
            function start() {
                var p = el('helpVideoPlayer');
                show('helpVideoLoading');
                var r = p.play();
                if (r && r.catch) {
                    r.catch(function (e) { if (e && e.name === 'NotAllowedError') { show('helpVideoTap'); } });
                }
            }
            (function bind() {
                var p = el('helpVideoPlayer');
                if (!p) { return; }
                p.addEventListener('playing', function () { show(null); });
                p.addEventListener('waiting', function () { if (p.getAttribute('src') && !p.paused) { show('helpVideoLoading'); } });
                p.addEventListener('error', function () { if (p.getAttribute('src')) { show('helpVideoError'); } });
                p.addEventListener('pause', function () { if (el('helpVideoLoading').classList.contains('on') && p.readyState >= 3) { show(null); } });
                el('helpVideoRetry').addEventListener('click', function () { var u = p.getAttribute('src'); p.removeAttribute('src'); p.load(); p.src = u; start(); });
                el('helpVideoStart').addEventListener('click', function () { start(); });
            })();
            document.addEventListener('click', function (e) {
                var b = e.target.closest('.help-video-open');
                if (!b || !b.dataset.url) { return; }
                e.preventDefault();
                var m = el('helpVideoModal');
                el('helpVideoTitle').textContent = b.dataset.title || 'Help video';
                var p = el('helpVideoPlayer');
                if (b.dataset.poster) { p.setAttribute('poster', b.dataset.poster); } else { p.removeAttribute('poster'); }
                p.src = b.dataset.url;
                var oc = b.closest('.offcanvas');
                if (oc && window.bootstrap) { bootstrap.Offcanvas.getOrCreateInstance(oc).hide(); }
                if (window.bootstrap) { bootstrap.Modal.getOrCreateInstance(m).show(); }
                start();
            });
            document.addEventListener('hidden.bs.modal', function (e) {
                if (e.target && e.target.id === 'helpVideoModal') { var p = el('helpVideoPlayer'); show(null); p.pause(); p.removeAttribute('src'); p.load(); }
            });
        })();
    </script>
@endonce
