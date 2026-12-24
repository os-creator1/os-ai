{{-- Linked clients ordered by attention: counts and fixed rule titles only. --}}
@extends('layouts/contentLayoutMaster')

@section('title', 'Client insights')

@section('page-style')
    @include('customer.business.insights._styles')
@endsection

@section('content')
<div class="bi" data-surface="agency-insights">
    <section class="bi-panel">
        <h1 class="bi-title">Clients needing attention</h1>
        <p class="bi-muted">{{ $total }} linked {{ \Illuminate\Support\Str::plural('client', $total) }}. Ordered by open high-impact findings.@if($truncated) Only the first {{ count($clients) }} are shown.@endif</p>
        @forelse($clients as $c)
            <article class="bi-item" data-role="client">
                <h3><a href="{{ route('customer.workspaces.clients.show', [$workspaceUid, $c['workspace_uid']]) }}">{{ $c['name'] }}</a></h3>
                <div class="bi-tags bi-muted">
                    <span>{{ $c['high_impact'] }} high impact</span>
                    <span>{{ $c['open'] }} open</span>
                    @if($c['week'] && $c['week']['new_leads'] !== null)
                        <span>Week of {{ $c['week']['from'] }}: {{ $c['week']['new_leads'] }} new {{ \Illuminate\Support\Str::plural('lead', $c['week']['new_leads']) }} ({{ $c['week']['previous_new_leads'] }} before), {{ $c['week']['booked'] }} booked</span>
                    @endif
                </div>
                @foreach($c['top'] as $title)<div>{{ $title }}</div>@endforeach
            </article>
        @empty
            <div class="bi-muted">No linked clients yet.</div>
        @endforelse
    </section>
</div>
@endsection
