{{-- HELP-01: video player used by the Help videos page and the Help button. Any .help-video-open button with data-url / data-title opens it. --}}
@once
    <div class="modal fade" id="helpVideoModal" tabindex="-1" aria-labelledby="helpVideoTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header py-2">
                    <h6 class="modal-title" id="helpVideoTitle">Help video</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-0 bg-black">
                    <video id="helpVideoPlayer" class="w-100 d-block" style="max-height:78vh" controls playsinline preload="metadata"></video>
                </div>
            </div>
        </div>
    </div>
    <script>
        (function () {
            function player() { return document.getElementById('helpVideoPlayer'); }
            document.addEventListener('click', function (e) {
                var b = e.target.closest('.help-video-open');
                if (!b || !b.dataset.url) { return; }
                e.preventDefault();
                var m = document.getElementById('helpVideoModal');
                document.getElementById('helpVideoTitle').textContent = b.dataset.title || 'Help video';
                var p = player();
                p.src = b.dataset.url;
                var oc = b.closest('.offcanvas');
                if (oc && window.bootstrap) { bootstrap.Offcanvas.getOrCreateInstance(oc).hide(); }
                if (window.bootstrap) { bootstrap.Modal.getOrCreateInstance(m).show(); }
                p.play().catch(function () {});
            });
            document.addEventListener('hidden.bs.modal', function (e) {
                if (e.target && e.target.id === 'helpVideoModal') { var p = player(); p.pause(); p.removeAttribute('src'); p.load(); }
            });
        })();
    </script>
@endonce
