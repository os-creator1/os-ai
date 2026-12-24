{{--
    Business Intelligence: today's briefing, the top actions, period reports and
    display preferences. Every word is fixed copy; every number is stored data.
--}}
@extends('layouts/contentLayoutMaster')

@section('title', 'Business insights')

@section('page-style')
    @include('customer.business.insights._styles')
@endsection

@php
    $r = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.insights.' . $name, array_merge([$workspaceUid, $businessUid], $extra));
    $sectionLabels = ['crm' => 'Leads and sales', 'calendar' => 'Bookings', 'conversations' => 'Messages and calls', 'documents' => 'Revenue', 'website' => 'Website', 'ads' => 'Advertising', 'marketing' => 'Marketing'];
    $months = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
@endphp

@section('content')
<div class="bi" data-surface="business-insights">
    <x-flash-alert />

    @if($errors->any())
        <x-alert variant="danger" icon="alert-circle" role="alert">{{ $errors->first() }}</x-alert>
    @endif

    <section class="bi-panel" data-role="briefing">
        <h1 class="bi-title">{{ $briefing['greeting'] }}</h1>
        @if($briefing['date'])
            <div class="bi-muted">Figures for {{ \Carbon\Carbon::parse($briefing['date'])->format('l, M j') }} ({{ $briefing['timezone'] }}); items marked "now" are live.</div>
        @endif
        <ul class="bi-lines">
            @forelse($briefing['lines'] as $line)
                <li data-source="{{ $line['source'] }}">{{ $line['text'] }} @if($line['source'] === 'live')<span class="bi-muted">(now)</span>@endif</li>
            @empty
                <li class="bi-muted">No business-wide figures to show.</li>
            @endforelse
        </ul>
    </section>

    <section class="bi-panel" data-role="actions">
        <h2 class="bi-h">Do these first</h2>
        @forelse($feed['insights'] as $i)
            <article class="bi-item" data-role="insight" data-type="{{ $i['type'] }}">
                <h3>{{ $i['headline'] }}</h3>
                <div>{{ $i['explanation'] }}</div>
                <div class="bi-tags bi-muted">
                    <span>{{ $i['category_label'] }}@if($i['location']) · {{ $i['location'] }}@endif @if($i['more_locations'])· +{{ $i['more_locations'] }} more location(s)@endif</span>
                    <span>{{ $i['urgency'] }}</span>
                    <span>{{ $i['impact']['level'] }} impact</span>
                    <span>{{ $i['confidence'] }}</span>
                    <span>{{ $i['date_range']['label'] }}</span>
                    @if($i['baseline'])<span>{{ $i['baseline']['label'] }}: {{ $i['baseline']['value'] }}</span>@endif
                </div>
                <div class="bi-muted">
                    @if($i['impact']['amount'])<strong>{{ $i['impact']['amount'] }}</strong> — @endif{{ $i['impact']['assumption'] }}
                </div>
                <div class="bi-actions">
                    @if($i['action']['url'])
                        <x-button :href="$i['action']['url']" variant="primary" size="sm">{{ $i['action']['label'] }}</x-button>
                    @endif
                    <x-button :href="$i['detail_url']" variant="secondary" size="sm">Details</x-button>
                    <form method="POST" action="{{ $r('resolve', [$i['id']]) }}">@csrf
                        <x-button type="submit" variant="secondary" size="sm">Resolved</x-button>
                    </form>
                    <form method="POST" action="{{ $r('snooze', [$i['id']]) }}">@csrf
                        <select name="days" class="form-select form-select-sm" aria-label="Snooze for">
                            <option value="1">1 day</option>
                            <option value="3">3 days</option>
                            <option value="7" selected>1 week</option>
                            <option value="30">30 days</option>
                        </select>
                        <x-button type="submit" variant="secondary" size="sm">Snooze</x-button>
                    </form>
                    <form method="POST" action="{{ $r('dismiss', [$i['id']]) }}">@csrf
                        <x-button type="submit" variant="secondary" size="sm">Dismiss</x-button>
                    </form>
                </div>
            </article>
        @empty
            <div class="bi-muted" data-role="no-actions">Nothing needs your attention in the checks that could run.</div>
        @endforelse
        @if($feed['total'] > count($feed['insights']))
            <a href="{{ route('customer.workspaces.businesses.growth.opportunities.index', [$workspaceUid, $businessUid]) }}">See all recommendations</a>
        @endif
    </section>

    @if($report)
        <section class="bi-panel" data-role="report">
            <h2 class="bi-h">Report</h2>
            <nav class="bi-tabs" aria-label="Report period">
                @foreach(['daily' => 'Yesterday', 'weekly' => 'Last week', 'monthly' => 'Last month'] as $key => $label)
                    <a href="{{ $r('index') }}?period={{ $key }}" class="@if($period === $key) is-active @endif" @if($period === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <p class="bi-muted">{{ $report['date_range']['from'] }} to {{ $report['date_range']['to'] }}, compared with: {{ strtolower($report['baseline']) }}. Small numbers move a lot; a change is not necessarily a trend.</p>
            @forelse($report['sections'] as $key => $section)
                @php($b = $section['breakdowns'] ?? [])
                @continue(empty($section['metrics']) && empty(array_filter($b)))
                <h3 class="bi-h">{{ $sectionLabels[$key] ?? ucfirst($key) }}</h3>
                @if(! empty($section['metrics']))
                    <div class="bi-table-wrap">
                        <table class="bi-table">
                            <thead><tr><th>Measure</th><th>This period</th><th>Before</th><th>Change</th></tr></thead>
                            <tbody>
                                @foreach($section['metrics'] as $m)
                                    <tr data-metric="{{ $m['key'] }}">
                                        <td>{{ $m['label'] }}</td>
                                        <td>{{ $m['display'] }}</td>
                                        <td>{{ $m['previous_display'] }}</td>
                                        <td>@if($m['change']){{ $m['change']['percent'] !== null ? sprintf('%+d%%', $m['change']['percent']) : ($m['key'] === 'collected' || str_ends_with($m['key'], 'micros') ? '' : ($m['change']['delta'] === 0 ? 'No change' : sprintf('%+d', $m['change']['delta']))) }}@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div class="bi-grid bi-muted">
                    @if(! empty($b['best_services']))<div><strong>Best-selling services</strong>@foreach($b['best_services'] as $name => $n)<div>{{ $name }}: {{ $n }}</div>@endforeach</div>@endif
                    @if(! empty($b['lost_reasons']))<div><strong>Lost-deal reasons</strong>@foreach($b['lost_reasons'] as $name => $n)<div>{{ $name }}: {{ $n }}</div>@endforeach</div>@endif
                    @if(! empty($b['lead_sources']))<div><strong>Closed deals by source</strong>@foreach($b['lead_sources'] as $name => $s)<div>{{ ucfirst((string) $name) }}: {{ $s['won'] }} won, {{ $s['lost'] }} lost</div>@endforeach</div>@endif
                    @if(! empty($b['stage_reach']))<div><strong>Stages reached by new deals</strong>@foreach($b['stage_reach'] as $name => $n)<div>{{ $name }}: {{ $n }}</div>@endforeach</div>@endif
                    @if(! empty($b['sms_campaigns']))<div><strong>Text campaigns</strong>@foreach($b['sms_campaigns'] as $c)<div>{{ $c['name'] }}: {{ $c['sent'] }} sent, {{ $c['failed'] }} failed</div>@endforeach</div>@endif
                    @if(! empty($b['email_recipients']))<div><strong>Email outcomes</strong>@foreach($b['email_recipients'] as $name => $n)<div>{{ ucfirst(str_replace('_', ' ', $name)) }}: {{ $n }}</div>@endforeach</div>@endif
                </div>
                @if(! empty($section['seasonal']))
                    <div class="bi-muted"><strong>Won bookings by event month ({{ $section['seasonal']['sample'] }} over two years)</strong>
                        <div class="bi-grid">@foreach($section['seasonal']['by_month'] as $month => $n)<div>{{ $months[$month] }}: {{ $n }}</div>@endforeach</div>
                    </div>
                @endif
            @empty
                <div class="bi-muted">No report sections are available to you.</div>
            @endforelse
        </section>
    @endif

    <section class="bi-panel" data-role="preferences">
        <h2 class="bi-h">What to show me</h2>
        <form method="POST" action="{{ $r('preferences') }}">
            @csrf
            <div class="bi-table-wrap">
                <table class="bi-table">
                    <thead><tr><th>Area</th><th>Show first</th><th>Hide</th></tr></thead>
                    <tbody>
                        @foreach($categories as $c)
                            <tr>
                                <td>{{ $c->label() }}</td>
                                <td><input type="checkbox" class="form-check-input" name="priority_categories[]" value="{{ $c->value }}" aria-label="Show {{ $c->label() }} first" @checked(in_array($c->value, $prioritised, true))></td>
                                <td><input type="checkbox" class="form-check-input" name="muted_categories[]" value="{{ $c->value }}" aria-label="Hide {{ $c->label() }}" @checked(in_array($c->value, $muted, true))></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-button type="submit" variant="primary" size="sm">Save preferences</x-button>
        </form>
    </section>
</div>
@endsection
