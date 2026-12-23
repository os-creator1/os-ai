@extends('customer.agency.seo._layout')
@section('seo-page', 'activity')
@section('seo-title', 'Activity')
@section('seo-sub', 'Only things that actually happened.')
@section('seo-actions')
    <form method="GET"><select class="in" name="client" aria-label="Client" onchange="this.form.submit()"><option value="">All clients</option>
        @foreach($clients as $c)<option value="{{ $c['business']->uid }}" @selected($selected === $c['business']->uid)>{{ $c['business']->name }}</option>@endforeach
    </select></form>
@endsection
@section('seo')
<div class="card">@include('customer.agency.seo._activity', ['items' => $items])</div>
<div>{{ $items->links() }}</div>
@endsection
