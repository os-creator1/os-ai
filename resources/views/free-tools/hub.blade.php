{{-- The Free tools hub. On the main site it sits in the marketing layout (so "Free tools" is in the navigation); on the photo booth domain, in the Free Tools chrome. --}}
@extends($ft->onLandingHost ? 'free-tools.layout' : 'marketing.layout')

@push('head')
<link rel="stylesheet" href="{{ asset('marketing/css/free-tools.css') }}?v={{ is_file(public_path('marketing/css/free-tools.css')) ? filemtime(public_path('marketing/css/free-tools.css')) : 1 }}">
@endpush

@section('content')
<div class="lp">
@include('free-tools._hub')
</div>
@endsection

@section('footer')
@include('marketing.partials.footer-full')
@endsection
