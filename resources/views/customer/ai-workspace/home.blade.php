@extends('layouts/contentLayoutMaster')

{{--
    AI Home. Placement only: AiHomePresenter supplies what Home already knows. A section with
    nothing real to show says so or is left out; no figure here is a sample.
--}}
@section('title', 'Home')

@section('content')
@php
    $greeting = $ai['greeting'];
@endphp
@include('customer.ai-workspace._sidebar', ['nav' => $ai['nav'], 'business' => $ai['business'], 'conversations' => $ai['conversations']])
<div class="aiw-app" data-role="ai-home">
<div class="aiw-home">
    @if($dashboard->has(\App\Library\Dashboard\DashboardSnapshot::BAND_BILLING_EXCEPTION))
        @include('customer.dashboard.bands.billing-exception', ['exception' => $ai['billing']])
    @endif

    <header class="aiw-hello" data-home-only>
        <h1>{{ $greeting['salutation'] }}@if($greeting['name']), {{ $greeting['name'] }}@endif.</h1>
        <p data-role="ai-home-briefing">{{ $ai['briefing'] ?? "Today's summary for " . $ai['heading'] . " couldn't be loaded." }}</p>
        <p class="aiw-muted" data-role="ai-home-status">{{ $ai['status']['pill'] }}</p>
        <div data-role="ai-home-insight-briefing" hidden></div>
    </header>

    <div data-role="grove-chat" data-variant="home" data-suggestions="{{ json_encode(array_values(array_map(fn (array $s): string => $s['prompt'], $ai['suggestions']))) }}">
        <noscript><p>Turn on JavaScript to talk to Grove. Everything below still works.</p></noscript>
    </div>
    <details class="aiw-disclosure" data-home-only><summary>Grove asks before changing anything. How it uses AI</summary><p>{{ $ai['disclosure'] }}</p></details>

    @if($ai['onboarding'] !== null)
        <div data-home-only>@include($ai['onboarding']['view'], $ai['onboarding']['data'])</div>
    @endif

    <section aria-label="Your numbers{{ $ai['metricsPeriod'] ? ', ' . $ai['metricsPeriod'] : '' }}" data-role="ai-home-metrics" data-home-only>
        @if($ai['metricsFailed'])
            <p class="aiw-banner" role="alert"><span><b>We couldn't load your numbers.</b> Your data is safe.</span><a class="aiw-btn aiw-btn--s" href="{{ route('user.home') }}">Try again</a></p>
        @elseif($ai['metrics'] === [])
            <p class="aiw-empty">No figures are available for your role here.</p>
        @else
            <div class="aiw-metrics">
                @foreach($ai['metrics'] as $metric)
                    <button type="button" class="aiw-metric" data-ask-grove="Tell me more about {{ strtolower($metric->label) }}">
                        <span>{{ $metric->label }}</span><b>{{ $metric->figure }}</b><small>{{ $metric->comparisonSentence }}</small>
                    </button>
                @endforeach
            </div>
        @endif
    </section>

    <div class="aiw-grid" data-home-only>
        <div class="aiw-stack">
            <section class="aiw-panel" aria-labelledby="aiw-recs-title" data-role="ai-home-recommendations"
                @if($ai['insights'] !== null) data-insights-feed="{{ $ai['insights']['feed'] }}" data-insights-briefing="{{ $ai['insights']['briefing'] }}" data-insights-items="{{ $ai['insights']['items'] }}" @endif>
                <div class="aiw-panel__head"><h2 class="aiw-h2" id="aiw-recs-title">What needs you today</h2><small>Ranked by impact</small></div>
                @if($ai['recommendations'] === [])
                    @if($ai['recommendationsFailed'])
                        <p class="aiw-empty">Recommendations couldn't be checked just now.</p>
                    @else
                        <p class="aiw-empty">@include('customer.ai-workspace._i', ['n' => 'check'])<strong>You're all caught up</strong>No recommendations right now.</p>
                    @endif
                @else
                    <ol class="aiw-list">
                        @foreach($ai['recommendations'] as $rec)
                            <li class="aiw-rec">
                                <span class="aiw-rec__n">{{ $loop->iteration }}</span>
                                <div>
                                    <span class="aiw-rec__title">{{ $rec['title'] }}</span>
                                    <p class="aiw-rec__detail">{{ $rec['detail'] }}</p>
                                    <div class="aiw-actions">
                                        @if($rec['url'])<a class="aiw-btn aiw-btn--s aiw-btn--primary" href="{{ $rec['url'] }}">{{ $rec['action'] }}</a>@endif
                                        <button type="button" class="aiw-btn aiw-btn--s aiw-btn--quiet" data-ask-grove="{{ 'Explain this and what to do first: ' . $rec['title'] }}">Ask about it</button>
                                        @if($rec['status'] === 'approval')<span class="aiw-pill" data-status="approval">Waiting for approval</span>@endif
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>
        </div>

        <div class="aiw-stack">
            @if($ai['appointments'] !== null)
                <section class="aiw-panel" aria-labelledby="aiw-appts-title" data-role="ai-home-appointments">
                    <div class="aiw-panel__head"><h2 class="aiw-h2" id="aiw-appts-title">Coming up</h2><small>Next 14 days</small></div>
                    @if($ai['appointments']['failed'])
                        <p class="aiw-empty">Appointments couldn't be loaded.</p>
                    @elseif($ai['appointments']['items'] === [])
                        <p class="aiw-empty">@include('customer.ai-workspace._i', ['n' => 'cal'])Nothing booked in the next 14 days.</p>
                    @else
                        @foreach($ai['appointments']['items'] as $appointment)
                            <div class="aiw-row aiw-row--time">
                                <span class="aiw-row__time">{{ $appointment['when'] }}</span>
                                <span class="aiw-row__main"><span class="aiw-row__title">{{ $appointment['with'] }}</span><span class="aiw-row__detail">{{ $appointment['type'] }} · {{ $appointment['location'] }}</span></span>
                            </div>
                        @endforeach
                    @endif
                </section>
            @endif

            <section class="aiw-panel" aria-labelledby="aiw-activity-title" data-role="ai-home-activity">
                <div class="aiw-panel__head"><h2 class="aiw-h2" id="aiw-activity-title">Recent activity</h2></div>
                @if($ai['activityFailed'])
                    <p class="aiw-empty">Recent activity couldn't be loaded.</p>
                @elseif($ai['activity'] === [])
                    <p class="aiw-empty">Nothing recorded yet.</p>
                @else
                    @foreach($ai['activity'] as $row)
                        <div class="aiw-row">
                            <span class="aiw-row__main">
                                @if($row['url'])<a class="aiw-row__title" href="{{ $row['url'] }}">{{ $row['text'] }}</a>@else<span class="aiw-row__title">{{ $row['text'] }}</span>@endif
                                <span class="aiw-row__detail">{{ $row['at']->diffForHumans() }}</span>
                            </span>
                            @if($row['status'] === 'failed')<span class="aiw-pill" data-status="failed">Failed</span>@else<span></span>@endif
                        </div>
                    @endforeach
                @endif
            </section>

            <section class="aiw-panel" aria-labelledby="aiw-chats-title">
                <div class="aiw-panel__head"><h2 class="aiw-h2" id="aiw-chats-title">Recent conversations</h2></div>
                @forelse(array_slice($ai['conversations'], 0, 4) as $conversation)
                    <button type="button" class="aiw-row aiw-row--icon" data-open-conversation="{{ $conversation['uid'] }}">
                        @include('customer.ai-workspace._i', ['n' => 'msg'])<span class="aiw-row__main">{{ $conversation['title'] }}</span>@include('customer.ai-workspace._i', ['n' => 'right'])
                    </button>
                @empty
                    <p class="aiw-empty">Your conversations with Grove will appear here.</p>
                @endforelse
            </section>
        </div>
    </div>
</div>
</div>
@endsection
