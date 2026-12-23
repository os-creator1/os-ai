@extends('customer.agency.seo._layout')
@section('seo-page', 'clients')
@section('seo-title', 'Clients')
@section('seo-sub', 'Clients that need you come first.')
@section('seo')
@if($clients->isEmpty())
    <div class="card empty"><h2>No clients yet</h2><div class="mut">Link a client account and it appears here automatically.</div></div>
@else
    @include('customer.agency.seo._clients_table')
@endif
@endsection
