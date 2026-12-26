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

    @php
        $totalsText = fn (array $totals) => implode(' and ', array_map(fn ($c, $v) => \App\Library\Growth\GrowthMoney::format($v, $c), array_keys($totals), $totals));
        $today = $briefing['today'];
    @endphp
    @if($today['appointments'] !== null || ! empty($today['events']) || $briefing['changes'] !== null)
        <section class="bi-panel" data-role="today">
            <h2 class="bi-h">Today</h2>
            @foreach((array) $today['events'] as $title)<div>Event today: {{ $title }}</div>@endforeach
            @if($today['appointments'] !== null)
                @forelse($today['appointments'] as $a)
                    <div>{{ $a['at'] }} — {{ $a['what'] }} <span class="bi-muted">{{ $a['location'] }}</span></div>
                @empty
                    <div class="bi-muted">No appointments today.</div>
                @endforelse
            @endif
            @if($briefing['changes'] !== null)
                @foreach(['new' => 'New since your last briefing', 'grew' => 'Got bigger', 'cleared' => 'Cleared'] as $key => $label)
                    @if($briefing['changes'][$key] !== [])<div class="bi-muted"><strong>{{ $label }}:</strong> {{ implode(', ', $briefing['changes'][$key]) }}</div>@endif
                @endforeach
            @endif
        </section>
    @endif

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
                    @if($i['action']['plan_url'])
                        <button type="button" class="btn btn-sm btn-primary" data-bi-plan="{{ $i['action']['plan_url'] }}">Review and prepare</button>
                    @elseif($actionsUrl && $i['action']['proposal'])
                        <button type="button" class="btn btn-sm btn-primary" data-bi-prepare="{{ json_encode(['tool' => $i['action']['proposal']['tool'], 'args' => (object) $i['action']['proposal']['args']]) }}">{{ $i['action']['proposal']['label'] }}</button>
                    @endif
                    @if($i['action']['url'])
                        <x-button :href="$i['action']['url']" :variant="$i['action']['plan_url'] || ($actionsUrl && $i['action']['proposal']) ? 'secondary' : 'primary'" size="sm">{{ $i['action']['label'] }}</x-button>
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
                <div class="bi-plan" data-bi-plan-box hidden></div>
                <div class="bi-proposal" data-bi-proposal hidden></div>
            </article>
        @empty
            <div class="bi-muted" data-role="no-actions">Nothing needs your attention in the checks that could run.</div>
        @endforelse
        @if($feed['total'] > count($feed['insights']))
            <a href="{{ route('customer.workspaces.businesses.growth.opportunities.index', [$workspaceUid, $businessUid]) }}">See all recommendations</a>
        @endif
    </section>

    @if($revenue && $revenue['customers'] > 0)
        <section class="bi-panel" data-role="revenue">
            <h2 class="bi-h">Revenue needing attention</h2>
            <p class="bi-muted">{{ $revenue['customers'] }} {{ \Illuminate\Support\Str::plural('customer', $revenue['customers']) }}.
                @if($revenue['totals']['owed']) Owed and overdue: <strong>{{ $totalsText($revenue['totals']['owed']) }}</strong>.@endif
                @if($revenue['totals']['potential']) Written on open deals and quotes (not guaranteed): {{ $totalsText($revenue['totals']['potential']) }}.@endif
                @if($revenue['totals']['estimated']) Estimated from your average booking (not guaranteed): {{ $totalsText($revenue['totals']['estimated']) }}.@endif
            </p>
            @foreach($revenue['categories'] as $category)
                <details class="bi-item">
                    <summary>{{ $category['label'] }} ({{ $category['count'] }})</summary>
                    <div class="bi-table-wrap">
                        <table class="bi-table">
                            <thead><tr><th>Record</th><th>Amount</th><th>Kind of figure</th><th>Since</th></tr></thead>
                            <tbody>
                                @foreach($category['records'] as $record)
                                    <tr>
                                        <td>{{ $record['label'] }}@if($record['also'])<div class="bi-muted">Also: {{ implode(', ', $record['also']) }}</div>@endif</td>
                                        <td>{{ $record['value_minor'] === null ? 'Not recorded' : \App\Library\Growth\GrowthMoney::format($record['value_minor'], $record['currency']) }}</td>
                                        <td>{{ ucfirst($record['basis']) }}</td>
                                        <td>{{ \Illuminate\Support\Str::substr($record['since'], 0, 10) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endforeach
            <ul class="bi-muted">@foreach($revenue['assumptions'] as $note)<li>{{ $note }}</li>@endforeach</ul>
        </section>
    @endif

    @if($events)
        <section class="bi-panel" data-role="events">
            <h2 class="bi-h">Events</h2>
            @if($events['open_dates'] === null)
            @elseif(!$events['open_dates']['availability_recorded'])
                <p class="bi-muted">Open dates need staff availability: an empty calendar is not the same as being free.</p>
            @else
            <p>{{ $events['open_dates']['open'] }} of the next {{ $events['open_dates']['of'] }} event days you can work (90 days) are open.
                @if($events['open_dates']['dates'])<span class="bi-muted">Next: {{ implode(', ', array_map(fn ($d) => \Carbon\Carbon::parse($d)->format('M j'), array_slice($events['open_dates']['dates'], 0, 6))) }}</span>@endif</p>
            @endif
            <div class="bi-grid bi-muted">
                <div><strong>Next 60 days</strong><div>{{ $events['upcoming']['count'] }} booked</div>
                    @foreach(['missing_venue' => 'without a venue', 'without_payment' => 'without a payment', 'unsigned_contract' => 'with an unsigned contract'] as $key => $label)
                        @if($events['upcoming'][$key] !== null)<div>{{ $events['upcoming'][$key] }} {{ $label }}</div>@endif
                    @endforeach
                </div>
                @if($events['packages']['booked_services'])<div><strong>Most booked</strong>@foreach($events['packages']['booked_services'] as $p)<div>{{ $p['name'] }}: {{ $p['bookings'] }}@if($p['value']) · {{ $totalsText($p['value']) }}@endif</div>@endforeach</div>@endif
                @if($events['packages']['sold_items'])<div><strong>Sold on signed documents</strong>@foreach($events['packages']['sold_items'] as $p)<div>{{ $p['name'] }}: {{ $p['quantity'] }} · {{ $totalsText($p['value']) }}</div>@endforeach</div>@endif
                @if($events['event_types']['types'])<div><strong>By event type ({{ $events['event_types']['classified'] }} of {{ $events['event_types']['of'] }} deals classified)</strong>
                    @foreach($events['event_types']['types'] as $t)<div>{{ ucfirst($t['type']) }}: {{ $t['bookings'] }} booked @if($t['average_value']), average {{ $totalsText($t['average_value']) }}@endif @if($t['win_rate_percent'] !== null), {{ $t['win_rate_percent'] }}% won @endif</div>@endforeach</div>@endif
                @if($events['lead_sources'])<div><strong>Lead sources</strong>@foreach($events['lead_sources'] as $s)<div>{{ ucfirst($s['source']) }}: {{ $s['won'] }} won, {{ $s['lost'] }} lost</div>@endforeach</div>@endif
                <div><strong>Booking facts</strong>
                    @if($events['lead_time_days'])<div>Booked a median of {{ $events['lead_time_days']['median'] }} days ahead ({{ $events['lead_time_days']['sample'] }} events)</div>@endif
                    @foreach((array) $events['revenue_per_event'] as $currency => $r_)<div>{{ \App\Library\Growth\GrowthMoney::format($r_['average_minor'], $currency) }} collected per event ({{ $r_['events'] }} events)</div>@endforeach
                    @if($events['add_on_rate'])<div>{{ $events['add_on_rate']['percent'] }}% of {{ $events['add_on_rate']['sample'] }} signed documents had an extra line item</div>@endif
                    @if($events['repeat_corporate']['count'])<div>{{ $events['repeat_corporate']['count'] }} corporate {{ \Illuminate\Support\Str::plural('customer', $events['repeat_corporate']['count']) }} due to be asked again</div>@endif
                </div>
                @if($events['seasonal'])<div><strong>Booked events by month ({{ $events['seasonal']['sample'] }})</strong>@foreach($events['seasonal']['by_event_month'] as $month => $n)@if($n)<div>{{ $months[$month] }}: {{ $n }}</div>@endif @endforeach</div>@endif
            </div>
            <p class="bi-muted">{{ $events['unavailable']['profit_by_package'] }}</p>
        </section>
    @endif

    @php($missing = array_values(array_filter($coverage, fn ($a) => ! $a['ready'])))
    @if($missing !== [])
        <section class="bi-panel" data-role="coverage">
            <h2 class="bi-h">Not checked yet</h2>
            <p class="bi-muted">These areas cannot be judged until something is connected or recorded. No finding there does not mean all is well.</p>
            @foreach($missing as $area)
                <div class="bi-item"><strong>{{ $area['label'] }}</strong><div class="bi-muted">{{ $area['needs'] }} @if($area['url'])<a href="{{ $area['url'] }}">Open</a>@endif</div></div>
            @endforeach
        </section>
    @endif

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

    @if($packages !== [])
        <section class="bi-panel" data-role="package-economics">
            <h2 class="bi-h">Package costs (private)</h2>
            <p class="bi-muted">Only you and people with Payments &amp; Contracts can see this; customers never do. Estimated contribution is the price less the direct costs you record. It is not net profit: rent, tax, software and your own time are not included.</p>
            @error('costs')<p class="text-danger" role="alert">{{ $message }}</p>@enderror
            @foreach($packages as $p)
                <details class="bi-item" data-role="package">
                    <summary><strong>{{ $p['name'] }}</strong>
                        <span class="bi-muted">
                            {{ $p['price_minor'] === null ? 'Quote only' : \App\Library\Growth\GrowthMoney::format($p['price_minor'], $p['currency']) }} ·
                            @if($p['contribution_minor'] !== null)
                                estimated contribution {{ $p['contribution_minor'] < 0 ? '−' : '' }}{{ \App\Library\Growth\GrowthMoney::format(abs($p['contribution_minor']), $p['currency']) }}@if($p['margin_percent'] !== null) ({{ $p['margin_percent'] }}%)@endif
                            @else
                                no contribution figure until costs are recorded
                            @endif
                        </span>
                    </summary>
                    @if($p['cost_total_minor'] !== null && $p['missing'] !== [])
                        <p class="bi-muted">Not recorded, so not subtracted: {{ strtolower(implode(', ', $p['missing'])) }}.</p>
                    @endif
                    @if($p['sold_contribution_minor'] !== null)
                        <p class="bi-muted">On {{ $p['sold_quantity'] }} sold on signed documents in the last year, after today's costs: {{ $p['sold_contribution_minor'] < 0 ? '−' : '' }}{{ \App\Library\Growth\GrowthMoney::format(abs($p['sold_contribution_minor']), $p['currency']) }}.</p>
                    @endif
                    @if($p['currency'] !== '')
                        <form method="POST" action="{{ $r('package-costs', [$p['uid']]) }}" class="bi-grid">
                            @csrf
                            @foreach(\App\Library\Insights\PackageEconomics::COSTS as $key => $label)
                                <label class="bi-muted">{{ $label }} ({{ $p['currency'] }})
                                    <input type="text" inputmode="decimal" class="form-control form-control-sm" name="{{ $key }}" maxlength="15"
                                        value="{{ $p['costs'][$key] === null ? '' : \App\Library\Catalog\CatalogMoney::toInput($p['costs'][$key], $p['currency']) }}">
                                </label>
                            @endforeach
                            <div><x-button type="submit" variant="secondary" size="sm">Save costs</x-button></div>
                        </form>
                    @else
                        <p class="bi-muted">Give this package a price and currency to record costs.</p>
                    @endif
                </details>
            @endforeach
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

@section('page-script')
    <script>window.biActionsUrl = @json($actionsUrl);</script>
    <script src="{{ asset('js/insights-actions.js') }}"></script>
@endsection
