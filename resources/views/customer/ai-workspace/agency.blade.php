@extends('layouts/contentLayoutMaster')

{{-- AI Home for an Agency. Every row names its client; nothing changes a client from this page. --}}
@section('title', 'Home')

@section('content')
@php
    $c = $ai['counts'];
    $filters = array_filter([
        'all' => ['All clients', $c['clients']],
        'attention' => ['Need attention', $c['attention']],
        'declining' => $ai['leadsAvailable'] ? ['Declining leads', $c['declining']] : null,
        'incomplete' => ['Incomplete setup', $c['incomplete']],
        'approvals' => ['Pending approvals', $c['approvals']],
        'website' => ['Website not live', $c['website']],
    ]);
@endphp
@include('customer.ai-workspace._sidebar', ['nav' => $ai['nav'], 'business' => $ai['business'], 'conversations' => null])
<div class="aiw-app" data-role="ai-agency-home" @if($ai['grove']) data-grove="{{ $ai['grove'] }}" @endif>
<div class="aiw-home aiw-home--wide">
    <header class="aiw-hello">
        <h1>{{ $ai['userName'] !== '' ? $ai['userName'] . ', here is ' . $ai['heading'] : $ai['heading'] }}.</h1>
        <p data-role="ai-agency-briefing">
            @if($c['clients'] === 0)
                You have no client accounts yet.
            @else
                <b>{{ $c['attention'] }} of {{ $c['clients'] }} {{ \Illuminate\Support\Str::plural('client', $c['clients']) }}</b> {{ $c['attention'] === 1 ? 'has' : 'have' }} an urgent flag, and
                <b>{{ $c['approvals'] }} {{ \Illuminate\Support\Str::plural('change', $c['approvals']) }}</b> {{ $c['approvals'] === 1 ? 'is' : 'are' }} waiting for approval.
            @endif
        </p>
        @if($ai['unavailable'] !== [])
            <p class="aiw-error" role="status">Couldn't load: {{ implode(', ', $ai['unavailable']) }}. Those columns show a dash.</p>
        @endif
    </header>

    @if($ai['account'])<p class="aiw-banner"><span>{{ $ai['account']['sentence'] }}</span></p>@endif
    @if($ai['capacity'])<p class="aiw-muted m-0">{{ $ai['capacity']['sentence'] }}</p>@endif

    <div data-role="ai-agency-console"></div>

    <section class="aiw-panel" aria-labelledby="aiw-clients-title">
        <div class="aiw-panel__head"><h2 class="aiw-h2" id="aiw-clients-title">Client health</h2><small data-role="ai-agency-selected"></small></div>
        @if($ai['rows'] === [])
            <p class="aiw-empty">Clients you manage will appear here. @isset($ai['links']['clients'])<a href="{{ $ai['links']['clients'] }}">Manage client accounts</a>@endisset</p>
        @else
            <div class="aiw-panel__body">
                <ul class="aiw-chips" aria-label="Filter clients">
                    @foreach($filters as $key => [$label, $count])
                        <li><button type="button" class="aiw-chip" data-client-filter="{{ $key }}" aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}">{{ $label }} <span class="aiw-muted">{{ $count }}</span></button></li>
                    @endforeach
                </ul>
            </div>
            <p class="aiw-empty" data-role="ai-agency-none" hidden>No client matches that right now.</p>
            <div class="aiw-scroll" tabindex="0" role="region" aria-label="Clients">
                <table class="aiw-table" data-role="ai-agency-clients">
                    <thead><tr>
                        @if($ai['grove'])<th scope="col"><input type="checkbox" class="aiw-check" data-role="ai-agency-all" aria-label="Select all active clients"></th>@endif
                        <th scope="col">Client</th><th scope="col">Needs attention</th>
                        @if($ai['leadsAvailable'])<th scope="col">New leads this week</th>@endif
                        <th scope="col">Waiting approval</th><th scope="col">Website</th><th scope="col">Setup</th><th scope="col"><span class="visually-hidden">Open</span></th>
                    </tr></thead>
                    <tbody>
                        @foreach($ai['rows'] as $row)
                            <tr data-client="{{ $row['uid'] }}" data-name="{{ $row['name'] }}" data-attention="{{ $row['attention'] !== [] ? 1 : 0 }}" data-declining="{{ $row['declining'] ? 1 : 0 }}" data-incomplete="{{ $row['incomplete'] ? 1 : 0 }}" data-approvals="{{ $row['approvals'] ? 1 : 0 }}" data-website="{{ $row['website'] === false ? 1 : 0 }}" @class(['is-off' => ! $row['active']])>
                                @if($ai['grove'])<td><input type="checkbox" class="aiw-check" data-role="ai-agency-pick" value="{{ $row['uid'] }}" aria-label="Select {{ $row['name'] }}" @disabled(! $row['active'])></td>@endif
                                <th scope="row">{{ $row['name'] }}</th>
                                <td>@forelse($row['attention'] as $line)<span class="d-block">{{ $line }}</span>@empty<span class="aiw-muted">Nothing flagged</span>@endforelse</td>
                                @if($ai['leadsAvailable'])<td>@if($row['leads']){{ $row['leads']['now'] }} <span class="aiw-muted">was {{ $row['leads']['before'] ?? '—' }}</span>@else — @endif</td>@endif
                                <td>{{ $row['approvals'] ?? '—' }}</td>
                                <td>{{ $row['website'] === null ? '—' : ($row['website'] ? 'Live' : 'Not live') }}</td>
                                <td><span class="aiw-pill {{ $row['incomplete'] ? 'aiw-pill--warn' : 'aiw-pill--good' }}">{{ $row['incomplete'] ? 'Incomplete' : 'Done' }}</span></td>
                                <td>
                                    @if($row['openUrl'])
                                        <form method="POST" action="{{ $row['openUrl'] }}">@csrf<button type="submit" class="aiw-btn aiw-btn--s" aria-label="Open {{ $row['name'] }}">Open</button></form>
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

    <div class="aiw-grid">
        <section class="aiw-panel" aria-labelledby="aiw-bulk-title">
            <div class="aiw-panel__head"><h2 class="aiw-h2" id="aiw-bulk-title">Approvals and agency screens</h2></div>
            @foreach(['approvals' => 'Review pending approvals', 'posts' => 'Google posts queue', 'seo' => 'Agency SEO overview', 'clients' => 'Manage client accounts', 'setup' => "Finish a client's setup"] as $key => $label)
                @isset($ai['links'][$key])<div class="aiw-row"><a class="aiw-row__title" href="{{ $ai['links'][$key] }}">{{ $label }}</a><span></span></div>@endisset
            @endforeach
        </section>
        @if($ai['spending'])
            <section class="aiw-panel" aria-labelledby="aiw-spend-title" data-role="ai-agency-spending">
                <div class="aiw-panel__head"><h2 class="aiw-h2" id="aiw-spend-title">SEO spending this month</h2></div>
                <dl class="aiw-pairs aiw-panel__body">
                    <div><dt>Spent</dt><dd>{{ $ai['spending']['spent'] }}</dd></div>
                    <div><dt>Reserved</dt><dd>{{ $ai['spending']['reserved'] }}</dd></div>
                    <div><dt>Monthly cap</dt><dd>{{ $ai['spending']['cap'] ?? 'Not set' }}</dd></div>
                </dl>
            </section>
        @endif
    </div>
</div>
</div>
@endsection
