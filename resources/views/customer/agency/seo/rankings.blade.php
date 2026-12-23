@extends('customer.agency.seo._layout')
@section('seo-page', 'rankings')
@section('seo-title', 'Rank tracking')
@section('seo-sub', 'Map and website positions across clients.')
@section('seo')
<div class="kpis" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr))">
    <div class="kpi"><b>{{ $clients->sum('tracked') }}</b><span>Tracked searches</span></div>
    <div class="kpi"><b>{{ $clients->sum('top3') }}</b><span>In the top 3</span></div>
    <div class="kpi"><b>{{ \App\Library\AgencySeo\AgencyBudget::money($perCheck) }}</b><span>Cost per search check</span><span class="note">map and website result</span></div>
    <div class="kpi"><b>{{ \App\Library\AgencySeo\AgencyBudget::money($spend['total']) }}</b><span>Spent this month</span></div>
</div>
<div class="card"><div class="scroll"><table data-table="rank">
    <thead><tr><th data-sort>Client</th><th data-sort class="num">Tracked</th><th data-sort class="num">Top 3</th><th data-sort class="num">Avg map position</th><th data-sort class="num">Change</th><th></th></tr></thead>
    <tbody>
        @foreach($clients as $c)
            <tr class="hov"><td data-v="{{ $c['business']->name }}">{{ $c['business']->name }}</td><td class="num">{{ $c['tracked'] }}</td><td class="num">{{ $c['top3'] }}</td>
                <td class="num" data-v="{{ $c['position'] }}">{{ $c['position'] ?? '—' }}</td><td class="num" data-v="{{ $c['position_change'] }}">{{ $c['position_change'] === null ? '—' : ($c['position_change'] > 0 ? '▲ ' : ($c['position_change'] < 0 ? '▼ ' : '')).abs($c['position_change']) }}</td>
                <td><a class="btn s" href="{{ route('customer.workspaces.agency.seo.client', [$agencyWorkspace->uid, $c['business']->uid, 'tab' => 'rankings']) }}">Details</a></td></tr>
        @endforeach
    </tbody>
</table></div></div>
<div class="card"><div class="ch"><h2>Latest map grids</h2></div><div class="pad g3">
    @forelse($scans as $scan)
        <div><b>{{ $clients->get($scan->business_id)['business']->name }}</b><div class="mut sm">{{ $scan->keyword }} · {{ $scan->completed_at->format('M j') }}</div>@include('customer.agency.seo._grid', ['scan' => $scan])</div>
    @empty
        <div class="mut">{{ $geoAvailable ? 'No grid scan yet. Prepare one from a client\'s Rankings tab.' : 'Map-grid scans are switched off on this server. Nothing has been bought.' }}</div>
    @endforelse
</div></div>
@endsection
