{{-- FNF-FILTER-01 (point 52): multi-select as a dropdown of checkboxes; posts name[] with the form --}}
<div class="dropdown fnf-check-dd" data-all="{{ $all }}">
    <button class="btn btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><span class="dd-label">{{ $all }}</span></button>
    <div class="dropdown-menu">
        @forelse ($items as $val => $label)
            @php($cid = 'dd_'.$name.'_'.substr(md5((string) $val), 0, 8))
            <div class="form-check"><input class="form-check-input" type="checkbox" name="{{ $name }}[]" value="{{ $val }}" id="{{ $cid }}" @checked(in_array((string) $val, $chosen, true))><label class="form-check-label small" for="{{ $cid }}">{{ $label }}</label></div>
        @empty
            <div class="small text-muted">Nothing to choose on this tab.</div>
        @endforelse
    </div>
</div>
