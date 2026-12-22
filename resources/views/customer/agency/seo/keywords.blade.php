@extends('customer.agency.seo._layout')
@section('seo-page', 'keywords')
@section('seo-title', 'Keywords')
@section('seo-sub', 'Searches worth watching for each client, and the pages that serve them.')
@section('seo')
@if($rows === [])
    <div class="card empty"><h2>No search ideas yet</h2><div class="mut">They appear once clients with services and a city have been audited.</div></div>
@else
    <div class="mgrow">
        <input class="in" type="search" placeholder="Search" aria-label="Search keywords" data-for="kw">
        <select class="in" data-for="kw" data-key="client" aria-label="Client"><option value="">All clients</option>@foreach($clients as $c)<option>{{ $c['business']->name }}</option>@endforeach</select>
        <select class="in" data-for="kw" data-key="group" aria-label="Group"><option value="">All groups</option>@foreach(collect($rows)->pluck('group')->unique() as $g)<option value="{{ $g }}">{{ ucfirst(str_replace('_', ' ', $g)) }}</option>@endforeach</select>
    </div>
    <div class="card"><div class="scroll"><table data-table="kw">
        <thead><tr><th data-sort>Search</th><th data-sort>Client</th><th data-sort>Group</th><th data-sort class="num">Position</th><th data-sort>Page</th><th data-sort>Tracked</th></tr></thead>
        <tbody>@foreach($rows as $r)
            <tr class="hov" data-client="{{ $r['client']->name }}" data-group="{{ $r['group'] }}"><td>{{ $r['phrase'] }}</td><td>{{ $r['client']->name }}</td><td>{{ ucfirst(str_replace('_', ' ', $r['group'])) }}</td>
                <td class="num" data-v="{{ $r['position'] }}">{{ $r['position'] ?? '—' }}</td><td>{{ $r['page'] ?? 'No page yet' }}</td><td><span class="pill {{ $r['tracked'] ? 'g' : '' }}">{{ $r['tracked'] ? 'Tracked' : 'Not tracked' }}</span></td></tr>
        @endforeach</tbody>
    </table></div>
    <div class="pad mgrow" data-pager="kw"><span class="note" data-count></span><span class="sp"></span><button type="button" class="btn s" data-prev>Previous</button><button type="button" class="btn s" data-next>Next</button></div></div>
    <div class="note">Search volume and difficulty are not shown because no keyword data provider is connected. Tracking starts only when you approve a package.</div>
@endif
@endsection
