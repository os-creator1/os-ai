@extends('layouts/contentLayoutMaster')

@section('title', 'Preview')

@section('content')
@include('customer.agency.seo._styles')
<section class="mgseo" data-page="gbp-preview">
    <div class="ph">
        <div><h1>{{ $business->name }}</h1><div class="mut">The next 30 days, before anything is switched on.</div></div>
        <a class="btn q" href="{{ $back }}">Back</a>
    </div>
    @include('customer.gbp._preview')
</section>
@endsection
