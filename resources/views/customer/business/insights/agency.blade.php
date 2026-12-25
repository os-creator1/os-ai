{{-- Linked client health: counts and fixed sentences only. --}}
@extends('layouts/contentLayoutMaster')

@section('title', 'Client health')

@section('page-style')
    @include('customer.business.insights._styles')
@endsection

@section('content')
@php $link = fn (array $query) => route('customer.workspaces.agency-insights.index', ['workspaceUid' => $workspaceUid] + array_filter($query)); @endphp
<div class="bi" data-surface="agency-insights">
    <section class="bi-panel">
        <h1 class="bi-title">Client health</h1>
        <p class="bi-muted">{{ $total }} linked {{ \Illuminate\Support\Str::plural('client', $total) }}. This describes what is recorded now; it does not predict whether a client will stay.</p>
        <div class="bi-tags">
            <a class="btn btn-sm btn-outline-secondary" href="{{ $link(['q' => $search]) }}" @if($concern === null) aria-current="page" @endif>All ({{ $total }})</a>
            @foreach(\App\Library\Insights\AgencyOverview::CONCERNS as $key => $label)
                @if($summary[$key] > 0)
                    <a class="btn btn-sm btn-outline-secondary" href="{{ $link(['concern' => $key, 'q' => $search]) }}" @if($concern === $key) aria-current="page" @endif>{{ $label }} ({{ $summary[$key] }})</a>
                @endif
            @endforeach
        </div>
        <form method="get" class="bi-actions">
            @if($concern)<input type="hidden" name="concern" value="{{ $concern }}">@endif
            <label class="bi-muted" for="bi-client-search">Find a client</label>
            <input id="bi-client-search" type="search" class="form-control form-control-sm bi-search" name="q" value="{{ $search }}" maxlength="80">
            <button type="submit" class="btn btn-sm btn-primary">Search</button>
        </form>
    </section>

    <section class="bi-panel">
        @forelse($clients as $c)
            <article class="bi-item" data-role="client">
                <h3><a href="{{ route('customer.workspaces.clients.show', [$workspaceUid, $c['workspace_uid']]) }}">{{ $c['name'] }}</a></h3>
                <div class="bi-tags bi-muted">
                    <span><strong>{{ $c['status'] }}</strong></span>
                    <span>{{ $c['leads']['current'] }} {{ \Illuminate\Support\Str::plural('lead', $c['leads']['current']) }} in 30 days ({{ $c['leads']['previous'] }} before)</span>
                    <span>{{ $c['bookings']['current'] }} booked ({{ $c['bookings']['previous'] }} before)</span>
                    <span>{{ $c['open'] }} open findings</span>
                </div>
                @if($c['concerns'] !== [])
                    <ul>@foreach($c['concerns'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
                @endif
                @if($c['top'] !== [])<div class="bi-muted">Top findings: {{ implode(' · ', $c['top']) }}</div>@endif
            </article>
        @empty
            <div class="bi-muted">{{ $total === 0 ? 'No linked clients yet.' : 'No client matches this filter.' }}</div>
        @endforelse

        @if($pages > 1)
            <nav class="bi-actions" aria-label="Pages">
                @if($page > 1)<a class="btn btn-sm btn-outline-secondary" href="{{ $link(['concern' => $concern, 'q' => $search, 'page' => $page - 1]) }}">Previous</a>@endif
                <span class="bi-muted">Page {{ $page }} of {{ $pages }} ({{ $matching }} clients)</span>
                @if($page < $pages)<a class="btn btn-sm btn-outline-secondary" href="{{ $link(['concern' => $concern, 'q' => $search, 'page' => $page + 1]) }}">Next</a>@endif
            </nav>
        @endif
    </section>
</div>
@endsection
