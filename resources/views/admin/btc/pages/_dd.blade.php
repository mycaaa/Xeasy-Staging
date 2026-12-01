{{-- BTC-DASH-58: searchable multi-select (checkboxes in a dropdown); posts name[] --}}
@php $chosen = array_map('strval', (array) request($name, [])); @endphp
<div class="dropdown btd-dd" data-all="{{ $all }}">
    <button class="btn btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><span class="lbl">{{ $all }}</span></button>
    <div class="dropdown-menu">
        @if (count($items) > 8)<input type="search" class="form-control form-control-sm btd-ddq" placeholder="Search" aria-label="Search {{ $all }}">@endif
        @forelse ($items as $val => $label)
            @php $cid = 'dd_'.$name.'_'.substr(md5((string) $val), 0, 8); @endphp
            <div class="form-check"><input class="form-check-input" type="checkbox" name="{{ $name }}[]" value="{{ $val }}" id="{{ $cid }}" @checked(in_array((string) $val, $chosen, true))><label class="form-check-label small" for="{{ $cid }}">{{ $label }}</label></div>
        @empty
            <div class="small text-muted">Nothing to choose.</div>
        @endforelse
    </div>
</div>
