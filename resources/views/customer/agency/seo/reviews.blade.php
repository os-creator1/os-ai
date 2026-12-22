@extends('customer.agency.seo._layout')
@section('seo-page', 'reviews')
@section('seo-title', 'Reviews')
@section('seo-sub', 'Requests, replies and what is missing, per client.')
@section('seo')
<div class="card"><div class="scroll"><table data-table="rev">
    <thead><tr><th data-sort>Client</th><th data-sort>Review link</th><th data-sort>Automatic requests</th><th data-sort class="num">Requests (30 days)</th><th data-sort class="num">Replies waiting</th><th data-sort class="num">Replies published</th></tr></thead>
    <tbody>@foreach($clients as $id => $c)
        @php $r = $replies->get($id, collect()); $f = $c['facts']; @endphp
        <tr class="hov"><td data-v="{{ $c['business']->name }}"><a href="{{ route('customer.workspaces.agency.seo.client', [$agencyWorkspace->uid, $c['business']->uid, 'tab' => 'reviews']) }}">{{ $c['business']->name }}</a></td>
            <td>{{ $f === null ? '—' : ($f['reviews']['link'] ? 'Saved' : 'Missing') }}</td><td>{{ $f === null ? '—' : ($f['reviews']['auto'] ? 'On' : 'Off') }}</td>
            <td class="num">{{ $requests->get($id, 0) }}</td><td class="num">{{ $r->firstWhere('status', 'draft')->n ?? 0 }}</td><td class="num">{{ $r->firstWhere('status', 'published')->n ?? 0 }}</td></tr>
    @endforeach</tbody>
</table></div></div>
<div class="card"><div class="ch"><h2>Waiting for you</h2></div><div class="list">
    @forelse($pending as $t)<a class="chk" href="{{ route('customer.workspaces.agency.seo.approvals', [$agencyWorkspace->uid]) }}#{{ $t->uid }}"><span class="sp">{{ $t->title }} <span class="mut">· {{ $t->business->name }}</span></span>@include('customer.agency.seo._status', ['status' => $t->status])</a>
    @empty<div class="empty"><div class="mut">Nothing waiting.</div></div>@endforelse
</div></div>
<div class="note">Google review counts and ratings for the whole profile are not stored, so they are not shown here. No incentives, no filtering of unhappy customers, and no keywords are requested.</div>
@endsection
