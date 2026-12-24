@extends('customer.agency.seo._layout')
@section('seo-page', 'gbp-client')
@section('seo-title', $business->name)
@section('seo-sub', 'Google Business Profile: permissions, health, changes and publishing.')
@section('seo-actions')
    <form method="POST" action="{{ route('customer.workspaces.agency.seo.client.settings', [$agencyWorkspace->uid, $business->uid]) }}">@csrf<input type="hidden" name="pause" value="{{ $paused ? 0 : 1 }}">
        <button class="btn {{ $paused ? 'p' : 'd' }}">{{ $paused ? 'Resume this client' : 'Pause this client' }}</button></form>
@endsection
@section('seo')
    <div><a href="{{ route('customer.workspaces.agency.seo.gbp', [$agencyWorkspace->uid]) }}">← All Google profiles</a></div>
    @include('customer.gbp._profile', ['self' => false,
        'post' => fn (string $name, array $extra = []) => route('customer.workspaces.agency.seo.gbp.'.$name, array_merge([$agencyWorkspace->uid, $business->uid], $extra))])
@endsection
