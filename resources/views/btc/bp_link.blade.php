{{-- Point 97 (16 Dec 2026): boarding-pass upload page for a Finance-made link (no login). It only receives files for
     the VNR boarding pass reconciliation inbox; it shows nothing about bookings or other uploads. --}}
@extends('layouts.standalone')
@section('title', 'Send boarding passes - VNR Seeds')
@push('head')
<style>
    body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #eef2f7; color: #1a2433; }
    .bpl { max-width: 560px; margin: 32px auto; background: #fff; border-radius: 10px; border-top: 6px solid #0B2545; padding: 24px 28px; box-shadow: 0 1px 3px rgba(11, 37, 69, .15); }
    .bpl h1 { font-size: 1.3rem; color: #0B2545; margin: 0 0 4px; }
    .bpl p { margin: 0 0 16px; color: #4a5568; font-size: .92rem; line-height: 1.45; }
    .bpl label { display: block; font-size: .85rem; font-weight: 600; margin: 12px 0 4px; }
    .bpl input { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #b8c2d1; border-radius: 6px; font-size: .95rem; }
    .bpl input:focus-visible, .bpl button:focus-visible { outline: 2px solid #0052CC; outline-offset: 2px; }
    .bpl .row { display: flex; gap: 12px; } .bpl .row > div { flex: 1; }
    .bpl button { margin-top: 18px; background: #0052CC; color: #fff; border: 0; border-radius: 6px; padding: 10px 18px; font-size: .95rem; cursor: pointer; }
    .bpl .ok { background: #e7f6ec; border: 1px solid #9fd8b0; color: #145a2c; padding: 10px 12px; border-radius: 6px; margin-bottom: 12px; }
    .bpl .err { background: #fdecea; border: 1px solid #f0b3ab; color: #8a1f11; padding: 10px 12px; border-radius: 6px; margin-bottom: 12px; }
    .bpl .hint { font-size: .8rem; color: #5b6676; font-weight: 400; }
</style>
@endpush
@section('content')
<div class="bpl">
    @if (! $link)
        <h1>This link is not valid</h1>
        <p>The upload link has expired or was switched off. Please ask VNR Seeds Finance for a new link.</p>
    @else
        <h1>Send boarding passes</h1>
        <p>For VNR Seeds company-booked air travel{{ $link->label ? ' ('.$link->label.')' : '' }}. Attach the boarding pass (PDF or photo). Several files can be sent at once.</p>
        @if (session('success'))<div class="ok" role="status">{{ session('success') }}</div>@endif
        @if ($errors->any())<div class="err" role="alert">{{ $errors->first() }}</div>@endif
        <form method="post" action="{{ route('bp.link.upload', $token) }}" enctype="multipart/form-data">@csrf
            <label for="f">Boarding pass files <span class="hint">PDF, JPG or PNG, up to 8 MB each, 20 files</span></label>
            <input id="f" type="file" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png" required>
            <label for="p">PNR <span class="hint">(if known)</span></label>
            <input id="p" name="pnr" maxlength="20" value="{{ old('pnr') }}" autocomplete="off">
            <div class="row">
                <div><label for="n">Passenger name</label><input id="n" name="name" maxlength="120" value="{{ old('name') }}"></div>
                <div><label for="d">Travel date</label><input id="d" type="date" name="date" value="{{ old('date') }}"></div>
            </div>
            <label for="s">Your name / agency <span class="hint">(optional)</span></label>
            <input id="s" name="sender" maxlength="120" value="{{ old('sender') }}">
            <button>Send</button>
        </form>
    @endif
</div>
@endsection
