@extends('layouts/contentLayoutMaster')

@section('title', 'Website Analytics')

@section('content')
    <section id="admin-platform-website-analytics">
        <p class="text-muted">
            Traffic to the public MotionGrove marketing websites: getmotiongrove.com (home, product, solutions, how it works, customers, pricing and the other public pages)
            and the photo booth and photographer websites (landing page, Free Tools and website offer page). Pick one website, or see all combined.
            Signed-in app traffic, /photobooth, /dogs and customer websites are not included. A confirmed booking is credited to the website the visit started on, once.
        </p>

        @if ($report)
            <form method="get" action="{{ $filterAction }}" class="wa-filters mb-1" data-testid="platform-site-filter">
                <input type="hidden" name="range" value="{{ $report['range'] }}">
                <div>
                    <label for="wa-site">Website</label>
                    <select id="wa-site" name="landing" class="form-select" onchange="this.form.submit()">
                        <option value="" @selected($report['site'] === null)>All websites combined</option>
                        @foreach ($report['sites'] as $domain => $label)
                            <option value="{{ $domain }}" @selected($report['site'] === $domain)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </form>
        @endif

        @include('customer.website-analytics._report', ['report' => $report, 'mode' => $mode, 'filterAction' => $filterAction])

        @if ($report)
            @php($fmt = fn ($n) => number_format((int) $n))
            <div class="wa" data-testid="platform-analytics-extras">
                <div class="wa-card" data-testid="platform-cta">
                    <h3>Calls to action</h3>
                    <div class="wa-kpis">
                        <div class="wa-kpi" data-metric="demo_clicks"><div class="v">{{ $fmt($report['cta']['demo_clicks']) }}</div><div class="l">“Book a demo” clicks</div></div>
                        <div class="wa-kpi" data-metric="signup_clicks"><div class="v">{{ $fmt($report['cta']['signup_clicks']) }}</div><div class="l">Sign-up button clicks</div></div>
                        <div class="wa-kpi is-goal" data-metric="confirmed_bookings"><div class="v">{{ $fmt($report['cta']['confirmed_bookings']) }}</div><div class="l">Confirmed demo bookings</div></div>
                        <div class="wa-kpi" data-metric="completed_signups"><div class="v">—</div><div class="l">Completed sign-ups (not attributable yet)</div></div>
                    </div>
                    <p class="wa-foot mb-0">Clicks count each interaction once. A confirmed booking is counted only after the appointment is stored, and only when that visit came through this site. Sign-ups are not linked back to the marketing visit yet, so no completion number is shown rather than a misleading zero.</p>
                </div>

                <div class="wa-grid">
                    <div class="wa-card" data-testid="platform-landing-pages">
                        <h3>Landing pages</h3>
                        @if ($report['landing_pages'])
                            <div class="wa-table-scroll"><table><thead><tr><th>Page</th><th class="num">Visits</th><th class="num">Visitors</th></tr></thead><tbody>
                                @foreach ($report['landing_pages'] as $row)<tr><td>{{ $row['path'] }}</td><td class="num">{{ $fmt($row['visits']) }}</td><td class="num">{{ $fmt($row['visitors']) }}</td></tr>@endforeach
                            </tbody></table></div>
                        @else
                            <p class="wa-foot mb-0">No visits in this range.</p>
                        @endif
                    </div>
                    <div class="wa-card" data-testid="platform-utm">
                        <h3>UTM campaigns</h3>
                        @if ($report['utm_campaigns'])
                            <div class="wa-table-scroll"><table><thead><tr><th>Campaign</th><th>Source</th><th>Medium</th><th class="num">Visits</th></tr></thead><tbody>
                                @foreach ($report['utm_campaigns'] as $row)<tr><td>{{ $row['campaign'] ?? '—' }}</td><td>{{ $row['source'] ?? '—' }}</td><td>{{ $row['medium'] ?? '—' }}</td><td class="num">{{ $fmt($row['visits']) }}</td></tr>@endforeach
                            </tbody></table></div>
                        @else
                            <p class="wa-foot mb-0">No visits with utm_source, utm_medium or utm_campaign in this range.</p>
                        @endif
                    </div>
                </div>

                @if ($report['steps'] ?? null)
                    <div class="wa-card" data-testid="platform-steps">
                        <h3>Where visitors go on the page</h3>
                        <p class="wa-foot">Share of the {{ $fmt($report['steps']['base']) }} visits that started on a page reporting these steps. Each counts once per visit; no personal data.</p>
                        <div class="wa-table-scroll"><table><thead><tr><th>Step</th><th class="num">Visits</th><th class="num">Share</th></tr></thead><tbody>
                            @foreach ($report['steps']['rows'] as $row)<tr><td>{{ $row['label'] }}</td><td class="num">{{ $fmt($row['visits']) }}</td><td class="num">{{ $row['share'] === null ? '—' : $row['share'] . '%' }}</td></tr>@endforeach
                        </tbody></table></div>
                    </div>
                @endif
            </div>
        @endif
    </section>
@endsection
