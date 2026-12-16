{{-- Testing point (16 Dec 2026, "odometer approval and approval settings tab: 503 Service Unavailable"): the odometer
     screens say why they cannot open (which company database, what is missing) instead of a bare 503 page. --}}
@extends('layouts.app')
@section('content')
<div class="page-content"><div class="container-fluid">
    <div class="card mt-3" style="max-width:760px">
        <div class="card-body">
            <h5 class="mb-2" style="color:#173B70">{{ $title }} cannot open here</h5>
            <p class="mb-2">{{ $why }}</p>
            @if (! empty($fix))<p class="mb-2"><b>What to do:</b> {{ $fix }}</p>@endif
            <p class="small text-muted mb-0">Company: {{ $company }} · database: {{ $db }}</p>
        </div>
    </div>
</div></div>
@endsection
