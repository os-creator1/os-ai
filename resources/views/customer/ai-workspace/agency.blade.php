@extends('layouts/contentLayoutMaster')

{{-- AI Home for an Agency. Every row names its client; nothing changes a client from this page. --}}
@section('title', 'Home')

@section('content')
@php
    $c = $ai['counts'];
    $filters = array_filter([
        'all' => ['All clients', $c['clients']],
        'attention' => ['Which clients need my attention?', $c['attention']],
        'declining' => $ai['leadsAvailable'] ? ['Which clients have declining leads?', $c['declining']] : null,
        'incomplete' => ['Which clients have incomplete setup?', $c['incomplete']],
        'approvals' => ['Show pending approvals', $c['approvals']],
        'website' => ['Which client websites are not live?', $c['website']],
    ]);
@endphp
<div class="aiw-home" data-role="ai-agency-home">
    <header class="aiw-hello">
        <h1 class="aiw-hello__title">{{ $ai['userName'] !== '' ? $ai['userName'] . ', here is ' . $ai['heading'] : $ai['heading'] }}</h1>
        <p class="aiw-hello__sub" data-role="ai-agency-briefing">
            @if($c['clients'] === 0)
                You have no client accounts yet.
            @else
                {{ $c['attention'] }} of {{ $c['clients'] }} {{ \Illuminate\Support\Str::plural('client', $c['clients']) }} {{ $c['attention'] === 1 ? 'needs' : 'need' }} attention.
                {{ $c['approvals'] }} {{ \Illuminate\Support\Str::plural('change', $c['approvals']) }} waiting for approval.
            @endif
        </p>
        @if($ai['unavailable'] !== [])
            <p class="aiw-error" role="status">Couldn't load: {{ implode(', ', $ai['unavailable']) }}. Those columns show a dash.</p>
        @endif
    </header>

    @if($ai['account'])<p class="aiw-banner">{{ $ai['account']['sentence'] }}</p>@endif
    @if($ai['capacity'])<p class="aiw-muted">{{ $ai['capacity']['sentence'] }}</p>@endif

    <section class="aiw-section" aria-labelledby="aiw-clients-title">
        <h2 class="aiw-h2" id="aiw-clients-title">Client health</h2>
        @if($ai['rows'] === [])
            <p class="aiw-empty">Clients you manage will appear here. @isset($ai['links']['clients'])<a href="{{ $ai['links']['clients'] }}">Manage client accounts</a>@endisset</p>
        @else
            <ul class="aiw-chips" aria-label="Questions about your clients">
                @foreach($filters as $key => [$label, $count])
                    <li><button type="button" class="aiw-chip" data-client-filter="{{ $key }}" aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}">{{ $label }} <span class="aiw-muted">{{ $count }}</span></button></li>
                @endforeach
            </ul>
            <p class="aiw-empty" data-role="ai-agency-none" hidden>No client matches that right now.</p>
            <div class="aiw-scroll" tabindex="0" role="region" aria-label="Clients">
                <table class="aiw-table" data-role="ai-agency-clients">
                    <thead><tr>
                        <th scope="col">Client</th><th scope="col">Needs attention</th>
                        @if($ai['leadsAvailable'])<th scope="col">New leads this week</th>@endif
                        <th scope="col">Waiting approval</th><th scope="col">Website</th><th scope="col">Setup</th><th scope="col"><span class="visually-hidden">Open</span></th>
                    </tr></thead>
                    <tbody>
                        @foreach($ai['rows'] as $row)
                            <tr data-attention="{{ $row['attention'] !== [] ? 1 : 0 }}" data-declining="{{ $row['declining'] ? 1 : 0 }}" data-incomplete="{{ $row['incomplete'] ? 1 : 0 }}" data-approvals="{{ $row['approvals'] ? 1 : 0 }}" data-website="{{ $row['website'] === false ? 1 : 0 }}">
                                <th scope="row">{{ $row['name'] }}</th>
                                <td>@forelse($row['attention'] as $line)<span class="d-block">{{ $line }}</span>@empty<span class="aiw-muted">Nothing flagged</span>@endforelse</td>
                                @if($ai['leadsAvailable'])<td>@if($row['leads']){{ $row['leads']['now'] }} <span class="aiw-muted">was {{ $row['leads']['before'] ?? '—' }}</span>@else — @endif</td>@endif
                                <td>{{ $row['approvals'] ?? '—' }}</td>
                                <td>{{ $row['website'] === null ? '—' : ($row['website'] ? 'Live' : 'Not live') }}</td>
                                <td>{{ $row['incomplete'] ? 'Incomplete' : 'Done' }}</td>
                                <td>
                                    @if($row['openUrl'])
                                        <form method="POST" action="{{ $row['openUrl'] }}">@csrf<button type="submit" class="btn btn-sm btn-outline-secondary" aria-label="Open {{ $row['name'] }}">Open</button></form>
                                    @else
                                        <span class="aiw-muted">Not active</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <div class="aiw-columns">
        <section class="aiw-section" aria-labelledby="aiw-bulk-title">
            <h2 class="aiw-h2" id="aiw-bulk-title">Work across clients</h2>
            <p class="aiw-muted">These open the agency screens, which show every affected client and wait for your approval.</p>
            <ul class="aiw-list">
                @foreach(['approvals' => 'Review pending approvals', 'posts' => 'Prepare Google posts for eligible clients', 'seo' => 'Agency SEO overview', 'clients' => 'Manage client accounts'] as $key => $label)
                    @isset($ai['links'][$key])<li class="aiw-row"><a class="aiw-row__title" href="{{ $ai['links'][$key] }}">{{ $label }}</a></li>@endisset
                @endforeach
            </ul>
        </section>
        @if($ai['spending'])
            <section class="aiw-section" aria-labelledby="aiw-spend-title" data-role="ai-agency-spending">
                <h2 class="aiw-h2" id="aiw-spend-title">SEO spending this month</h2>
                <dl class="aiw-pairs">
                    <div><dt>Spent</dt><dd>{{ $ai['spending']['spent'] }}</dd></div>
                    <div><dt>Reserved</dt><dd>{{ $ai['spending']['reserved'] }}</dd></div>
                    <div><dt>Monthly cap</dt><dd>{{ $ai['spending']['cap'] ?? 'Not set' }}</dd></div>
                </dl>
            </section>
        @endif
    </div>
</div>
@endsection
