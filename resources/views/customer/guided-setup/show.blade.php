@extends('layouts/contentLayoutMaster')

@section('title', 'Guided setup')

@section('page-style')
    <style>
        .gs-chat { max-height: 22rem; overflow-y: auto; }
        .gs-bubble { max-width: 90%; overflow-wrap: anywhere; }
        .gs-text { white-space: pre-wrap; }
        .gs-card { overflow-wrap: anywhere; }
        @media (max-width: 575.98px) { .gs-next { width: 100%; white-space: normal; } }
        #gs-cards, #gs-question, #gs-share, #gs-checklist, #gs-connections { scroll-margin-top: 6rem; }
        .gs-swatch { display: inline-block; width: 1.5rem; height: 1.5rem; border-radius: .25rem; vertical-align: middle; border: 1px solid currentColor; }
    </style>
@endsection

@section('content')
    @include('customer.guided-setup._agency-links')
    <div id="setup-panel" data-panel-url="{{ route('customer.guided-setup.panel', ['session' => $setup->uid]) }}">
        @include('customer.guided-setup._panel')
    </div>
@endsection

@section('page-script')
    <script src="{{ asset('js/guided-setup/setup.js') }}?v={{ @filemtime(public_path('js/guided-setup/setup.js')) }}"></script>
@endsection
