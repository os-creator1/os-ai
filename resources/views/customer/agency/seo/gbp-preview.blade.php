@extends('customer.agency.seo._layout')
@section('seo-page', 'gbp')
@section('seo-title', $business->name)
@section('seo-sub', 'The next 30 days, before anything is switched on.')
@section('seo-actions')
    <a class="btn q" href="{{ $back }}">Back to the client</a>
@endsection
@section('seo')
    @include('customer.gbp._preview')
@endsection
