{{--
    Monthly client SEO report (docs/product/AGENCY-SEO-BOARD.md), built by AgencySeoReport for one ACTIVE client of this
    Agency. Standalone on purpose: no app chrome, so "Print → Save as PDF" gives a clean, agency-branded page to send to
    the client. Every value is escaped Blade output; the accent colour is a validated #rrggbb or nothing.
--}}
@php $public = $public ?? false; $accent = $report['brand']['accent'] ?? '#2563eb'; @endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $report['business_name'] }} · SEO report · {{ $report['month_label'] }}</title>
    <style>
        :root { --accent: {{ $accent }}; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1f2937; background: #f3f4f6; }
        .page { max-width: 820px; margin: 24px auto; background: #fff; padding: 40px 48px; border-radius: 8px; }
        header { border-bottom: 3px solid var(--accent); padding-bottom: 16px; margin-bottom: 24px; }
        .brand { font-weight: 700; color: var(--accent); letter-spacing: .02em; }
        h1 { font-size: 26px; margin: 6px 0 2px; }
        h2 { font-size: 17px; margin: 28px 0 10px; }
        .muted { color: #6b7280; }
        .tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
        .tile { border: 1px solid #e5e7eb; border-radius: 8px; padding: 12px 14px; }
        .tile strong { display: block; font-size: 24px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; padding: 8px 6px; border-bottom: 1px solid #e5e7eb; }
        th { font-size: 13px; color: #6b7280; font-weight: 600; }
        .up { color: #047857; font-weight: 600; }
        .down { color: #b91c1c; font-weight: 600; }
        .toolbar { max-width: 820px; margin: 16px auto 0; display: flex; gap: 12px; align-items: center; justify-content: flex-end; }
        .toolbar a, .toolbar button { font: inherit; padding: 6px 12px; border-radius: 6px; border: 1px solid #d1d5db; background: #fff; color: #1f2937; text-decoration: none; cursor: pointer; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .page { margin: 0; padding: 0; max-width: none; border-radius: 0; }
        }
    </style>
</head>
<body>
    @unless($public)
    <nav class="toolbar" aria-label="Report">
        <a href="{{ route('customer.workspaces.agency.seo.index', [$agencyWorkspace->uid]) }}">Back to Client SEO</a>
        <form method="GET" action="{{ route('customer.workspaces.agency.seo.report', [$agencyWorkspace->uid, $business->uid]) }}">
            <label for="report-month" class="muted">Month</label>
            <input id="report-month" type="month" name="month" value="{{ $month }}" max="{{ now()->format('Y-m') }}">
            <button type="submit">Show</button>
        </form>
        <button type="button" onclick="window.print()">Print</button>
        @isset($report['summary'])<a href="{{ route('customer.workspaces.agency.seo.client.pdf', [$agencyWorkspace->uid, $business->uid, 'month' => $month]) }}">Download PDF</a>@endisset
    </nav>
    @endunless
    @if($public)<nav class="toolbar"><button type="button" onclick="window.print()">Print</button>@isset($pdfUrl)<a href="{{ $pdfUrl }}">Download PDF</a>@endisset</nav>@endif

    <main class="page" data-page="agency-seo-report">
        <header>
            <div class="brand">{{ $report['brand']['name'] }}</div>
            <h1>{{ $report['business_name'] }}</h1>
            <div class="muted">Local SEO report · {{ $report['month_label'] }}</div>
        </header>

        @isset($report['summary'])
            <section aria-labelledby="summary-heading">
                <h2 id="summary-heading">Summary</h2>
                <p>{{ $report['summary'] }}</p>
                <div class="tiles">
                    <div class="tile"><strong>{{ $report['traffic']['visits'] ?? '—' }}</strong> visits from search {{ $report['traffic']['visits'] === null ? '(not measured)' : '' }}</div>
                    <div class="tile"><strong>{{ $report['traffic']['enquiries'] ?? '—' }}</strong> enquiries from search</div>
                    <div class="tile"><strong>{{ $report['traffic']['bookings'] ?? '—' }}</strong> bookings from search</div>
                    <div class="tile"><strong>{{ $report['health'] ?? '—' }}</strong> SEO health (checklist score)</div>
                </div>
                @if($report['completed_work'] !== [])
                    <h2>Completed work</h2>
                    <ul>@foreach($report['completed_work'] as $work)<li>{{ $work['title'] }}{{ $work['verified'] ? ' (verified)' : '' }}</li>@endforeach</ul>
                @endif
            </section>
        @endisset

        <section aria-labelledby="done-heading">
            <h2 id="done-heading">What we did this month</h2>
            <div class="tiles">
                <div class="tile" data-stat="google_posts"><strong>{{ $report['google_posts'] }}</strong> Google posts</div>
                <div class="tile" data-stat="google_photos"><strong>{{ $report['google_photos'] }}</strong> Google photos</div>
                <div class="tile" data-stat="google_replies"><strong>{{ $report['google_replies'] }}</strong> review replies</div>
                <div class="tile" data-stat="reviews_requested"><strong>{{ $report['reviews_requested'] }}</strong> review requests sent</div>
                <div class="tile" data-stat="events_done"><strong>{{ $report['events_done'] }}</strong> events added to the website</div>
            </div>
        </section>

        <section aria-labelledby="rank-heading">
            <h2 id="rank-heading">Where you show on Google Maps</h2>
            @if(count($report['keywords']) === 0)
                <p class="muted">No searches are being tracked yet. We will start tracking your main "photo booth" searches.</p>
            @else
                <table>
                    <thead><tr><th scope="col">Search</th><th scope="col">Start of month</th><th scope="col">End of month</th><th scope="col">Change</th></tr></thead>
                    <tbody>
                        @foreach($report['keywords'] as $k)
                            <tr data-keyword>
                                <td>{{ $k['phrase'] }}</td>
                                <td>{{ $k['from'] !== null ? '#'.$k['from'] : 'Not shown' }}</td>
                                <td>{{ ! $k['checked'] ? 'Not checked' : ($k['to'] !== null ? '#'.$k['to'] : 'Not shown') }}</td>
                                <td>
                                    @if($k['from'] !== null && $k['to'] !== null && $k['to'] < $k['from'])
                                        <span class="up">Up {{ $k['from'] - $k['to'] }}</span>
                                    @elseif($k['from'] !== null && $k['to'] !== null && $k['to'] > $k['from'])
                                        <span class="down">Down {{ $k['to'] - $k['from'] }}</span>
                                    @elseif($k['from'] === null && $k['to'] !== null)
                                        <span class="up">New</span>
                                    @else
                                        <span class="muted">No change</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        @if(($report['google']['clicks'] ?? null) !== null || ($report['google']['sessions'] ?? null) !== null)
            <section aria-labelledby="google-heading">
                <h2 id="google-heading">Google's own measurements</h2>
                <table><thead><tr><th scope="col">Measure</th><th scope="col">This month</th><th scope="col">Month before</th></tr></thead><tbody>
                    @foreach(['clicks' => 'Search clicks', 'impressions' => 'Search impressions', 'position' => 'Average search position', 'sessions' => 'Organic sessions (Analytics)', 'conversions' => 'Organic key events'] as $key => $label)
                        <tr><td>{{ $label }}</td><td>{{ $report['google'][$key] ?? '—' }}</td><td>{{ $report['google_previous'][$key] ?? '—' }}</td></tr>
                    @endforeach
                </tbody></table>
            </section>
        @endif

        @if(! empty($gbp))
            @include('customer.agency._report-google', ['gbp' => $gbp])
        @endif

        <section aria-labelledby="next-heading">
            <h2 id="next-heading">Next month</h2>
            @if(! empty($report['strategy']))
                <ol>@foreach($report['strategy'] as $line)<li>{{ $line }}</li>@endforeach</ol>
            @elseif(count($report['next_actions']) === 0)
                <p class="muted">Everything is on track. We keep posting, collecting reviews and adding your events.</p>
            @else
                <ol>
                    @foreach($report['next_actions'] as $action)
                        <li>{{ $action['text'] }}</li>
                    @endforeach
                </ol>
            @endif
        </section>
    </main>
</body>
</html>
