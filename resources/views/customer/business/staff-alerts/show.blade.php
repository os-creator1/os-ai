@extends('layouts/contentLayoutMaster')

@section('title', $alert->businessName)

@section('content')
    <div class="card" data-role="staff-alert-full">
        <div class="card-body">
            <h4 class="card-title">{{ $alert->businessName }}</h4>
            <p class="text-muted"><time>{{ $alert->createdAt->diffForHumans() }}</time></p>
            {{-- The complete saved alert, escaped, one line per saved line. --}}
            <div data-role="staff-alert-message">{!! nl2br(e($alert->message)) !!}</div>
        </div>
    </div>
@endsection
