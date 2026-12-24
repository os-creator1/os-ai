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
<div class="aiw-home" data-role="ai-home">
    @if($dashboard->has(\App\Library\Dashboard\DashboardSnapshot::BAND_BILLING_EXCEPTION))
        @include('customer.dashboard.bands.billing-exception', ['exception' => $ai['billing']])
    @endif

    <header class="aiw-hello">
        <h1 class="aiw-hello__title">{{ $greeting['salutation'] }}@if($greeting['name']), {{ $greeting['name'] }}@endif</h1>
        <p class="aiw-hello__sub" data-role="ai-home-briefing">{{ $ai['briefing'] ?? "Today's summary for " . $ai['heading'] . " couldn't be loaded." }}</p>
        <p class="aiw-muted mb-0" data-role="ai-home-status">{{ $ai['status']['pill'] }}</p>
    </header>
    <div data-role="ai-home-insight-briefing" hidden></div>

    <div data-role="grove-chat" data-variant="home" data-suggestions="{{ json_encode(array_values(array_map(fn (array $s): string => $s['prompt'], $ai['suggestions']))) }}">
        <noscript><p>Turn on JavaScript to talk to Grove. Everything below still works.</p></noscript>
    </div>
    <details class="aiw-disclosure"><summary>Grove asks before changing anything. How it uses AI</summary><p>{{ $ai['disclosure'] }}</p></details>

    @if($ai['onboarding'] !== null)
        @include($ai['onboarding']['view'], $ai['onboarding']['data'])
    @endif

    <section class="aiw-section" aria-labelledby="aiw-metrics-title" data-role="ai-home-metrics">
        <h2 class="aiw-h2" id="aiw-metrics-title">Your numbers @if($ai['metricsPeriod'])<span class="aiw-muted">{{ $ai['metricsPeriod'] }}</span>@endif</h2>
        @if($ai['metricsFailed'])
            <p class="aiw-empty">These figures couldn't be loaded. <a href="{{ route('user.home') }}">Try again</a></p>
        @elseif($ai['metrics'] === [])
            <p class="aiw-empty">No figures are available for your role here.</p>
        @else
            <dl class="aiw-metrics">
                @foreach($ai['metrics'] as $metric)
                    <div class="aiw-metric">
                        <dt>{{ $metric->label }}</dt>
                        <dd class="aiw-metric__figure">{{ $metric->figure }}</dd>
                        <dd class="aiw-muted">{{ $metric->comparisonSentence }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </section>

    <div class="aiw-columns">
        <section class="aiw-section" aria-labelledby="aiw-recs-title" data-role="ai-home-recommendations"
            @if($ai['insights'] !== null) data-insights-feed="{{ $ai['insights']['feed'] }}" data-insights-briefing="{{ $ai['insights']['briefing'] }}" data-insights-items="{{ $ai['insights']['items'] }}" @endif>
            <h2 class="aiw-h2" id="aiw-recs-title">What to do next</h2>
            @if($ai['recommendations'] === [])
                <p class="aiw-empty">{{ $ai['recommendationsFailed'] ? "Recommendations couldn't be checked just now." : 'No recommendations right now.' }}</p>
            @else
                <ol class="aiw-list">
                    @foreach($ai['recommendations'] as $rec)
                        <li class="aiw-row">
                            <div class="aiw-row__main">
                                <span class="aiw-pill" data-status="{{ $rec['status'] }}">{{ $rec['status'] === 'approval' ? 'Waiting for approval' : 'Suggested' }}</span>
                                <span class="aiw-row__title">{{ $rec['title'] }}</span>
                                @if($rec['detail'])<span class="aiw-row__detail">{{ $rec['detail'] }}</span>@endif
                            </div>
                            <div class="aiw-row__actions">
                                <button type="button" class="btn btn-sm btn-link" data-ask-grove="{{ 'Explain this and what to do first: ' . $rec['title'] }}">Ask Grove</button>
                                @if($rec['url'])<a class="btn btn-sm btn-outline-secondary" href="{{ $rec['url'] }}">{{ $rec['action'] }}</a>@endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>

        <div>
            @if($ai['appointments'] !== null)
                <section class="aiw-section" aria-labelledby="aiw-appts-title" data-role="ai-home-appointments">
                    <h2 class="aiw-h2" id="aiw-appts-title">Upcoming appointments</h2>
                    @if($ai['appointments']['failed'])
                        <p class="aiw-empty">Appointments couldn't be loaded.</p>
                    @elseif($ai['appointments']['items'] === [])
                        <p class="aiw-empty">Nothing booked in the next 14 days.</p>
                    @else
                        <ul class="aiw-list">
                            @foreach($ai['appointments']['items'] as $appointment)
                                <li class="aiw-row">
                                    <div class="aiw-row__main">
                                        <span class="aiw-row__title">{{ $appointment['with'] }}</span>
                                        <span class="aiw-row__detail">{{ $appointment['type'] }} · {{ $appointment['location'] }}</span>
                                    </div>
                                    <span class="aiw-muted">{{ $appointment['when'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif

            <section class="aiw-section" aria-labelledby="aiw-activity-title" data-role="ai-home-activity">
                <h2 class="aiw-h2" id="aiw-activity-title">Recent activity</h2>
                @if($ai['activityFailed'])
                    <p class="aiw-empty">Recent activity couldn't be loaded.</p>
                @elseif($ai['activity'] === [])
                    <p class="aiw-empty">Nothing recorded yet.</p>
                @else
                    <ul class="aiw-list">
                        @foreach($ai['activity'] as $row)
                            <li class="aiw-row">
                                <div class="aiw-row__main">
                                    @if($row['url'])<a class="aiw-row__title" href="{{ $row['url'] }}">{{ $row['text'] }}</a>@else<span class="aiw-row__title">{{ $row['text'] }}</span>@endif
                                </div>
                                @if($row['status'] === 'failed')<span class="aiw-pill" data-status="failed">Failed</span>@endif
                                <span class="aiw-muted">{{ $row['at']->diffForHumans() }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="aiw-section" aria-labelledby="aiw-chats-title" data-role="ai-home-conversations">
                <h2 class="aiw-h2" id="aiw-chats-title">Recent conversations</h2>
                @if($ai['conversations'] === [])
                    <p class="aiw-empty">Your conversations with Grove will appear here.</p>
                @else
                    <ul class="aiw-list">
                        @foreach($ai['conversations'] as $conversation)
                            <li class="aiw-row">
                                <button type="button" class="aiw-row__button" data-open-conversation="{{ $conversation['uid'] }}">
                                    <span class="aiw-row__title">{{ $conversation['title'] }}</span>
                                    <span class="aiw-row__detail">{{ $conversation['preview'] }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    </div>

    <nav class="aiw-section" aria-labelledby="aiw-modules-title" data-role="ai-home-modules">
        <h2 class="aiw-h2" id="aiw-modules-title">Your workspace</h2>
        <ul class="aiw-modules">
            @foreach($ai['modules'] as $module)
                @php $moduleUrl = $module->url ?? $module->children[0]->url ?? null; @endphp
                @if($moduleUrl)
                    <li><a href="{{ $moduleUrl }}"><x-ds-icon :name="$module->icon" size="16" aria-hidden="true" /> {{ $module->label }}</a></li>
                @endif
            @endforeach
        </ul>
    </nav>
</div>
@endsection
