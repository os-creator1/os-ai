@extends('customer.agency.seo._layout')
@section('seo-page', 'client')
@section('seo-title', $business->name)
@section('seo-sub', implode(' · ', array_filter([$facts['services'][0] ?? null, $facts['locations'][0]['city'] ?? null, $row['automation']])))
@section('seo-actions')
    @include('customer.agency.seo._ring', ['score' => $row['health']])
    <form method="POST" action="{{ route('customer.workspaces.agency.seo.audit', [$agencyWorkspace->uid]) }}">@csrf<input type="hidden" name="clients[]" value="{{ $business->uid }}"><button class="btn">Run audit</button></form>
    <form method="POST" action="{{ route('customer.workspaces.agency.seo.client.settings', [$agencyWorkspace->uid, $business->uid]) }}">@csrf<input type="hidden" name="pause" value="{{ $settings->paused_at ? 0 : 1 }}"><button class="btn">{{ $settings->paused_at ? 'Resume' : 'Pause' }}</button></form>
    <a class="btn" href="{{ route('customer.workspaces.clients.show', [$agencyWorkspace->uid, $business->workspace->uid]) }}">Client account</a>
@endsection
@section('seo')
@php
    $link = fn (string $t) => route('customer.workspaces.agency.seo.client', [$agencyWorkspace->uid, $business->uid, 'tab' => $t]);
    $queueUrl = route('customer.workspaces.agency.seo.approvals', [$agencyWorkspace->uid]);
    $open = $tasks->filter(fn ($t) => in_array($t->status->value, ['awaiting_approval', 'blocked', 'failed', 'approved', 'scheduled'], true));
    $by = fn (array $categories) => $open->whereIn('category', $categories);
    $mirror = $facts['google']['mirror'] ?? null;
@endphp
<nav class="tabs" aria-label="Client sections">@foreach($tabs as $key => $label)<a class="{{ $tab === $key ? 'on' : '' }}" href="{{ $link($key) }}">{{ $label }}</a>@endforeach</nav>

@if($facts === null)
    <div class="card empty"><h2>Not audited yet</h2><div class="mut">The first audit runs automatically. You can also start it now.</div></div>
@elseif($tab === 'overview')
    <div class="kpis">
        @foreach(['Health score' => $row['health'], 'Avg map position' => $row['position'], 'Top-3 searches' => $row['tracked'] ? $row['top3'].' / '.$row['tracked'] : null,
            'Review requests (30 days)' => $row['requests'], 'Organic visits (30 days)' => $row['visits'], 'Organic enquiries (30 days)' => $row['enquiries']] as $label => $value)
            <div class="kpi"><b>{{ $value ?? '—' }}</b><span>{{ $label }}</span>@if($value === null)<span class="note">Not measured yet</span>@endif</div>
        @endforeach
    </div>
    <div class="g2">
        <div class="card"><div class="ch"><h2>Open items</h2></div><div class="list">
            @forelse($open as $t)
                <a class="chk" href="{{ $queueUrl }}#{{ $t->uid }}"><span class="sp">{{ $t->title }}</span>@include('customer.agency.seo._status', ['status' => $t->status])</a>
            @empty<div class="empty"><div class="mut">Nothing open.</div></div>@endforelse
        </div></div>
        <div class="card"><div class="ch"><h2>SEO health</h2></div><div class="pad">
            <p class="note">A transparent checklist score. It is not a Google ranking prediction. Checks without data are left out.</p>
            @foreach($facts['health']['areas'] ?? [] as $area)
                <details style="margin-bottom:8px"><summary class="hb"><span>{{ $area['label'] }}</span><span class="bar"><i style="width:{{ $area['score'] ?? 0 }}%"></i></span><b>{{ $area['score'] ?? '—' }}</b></summary>
                    @foreach($area['checks'] as $check)<div class="sm {{ $check['pass'] === false ? 'dn' : ($check['pass'] ? 'up' : 'mut') }}">{{ $check['pass'] === null ? '– Not measured: ' : ($check['pass'] ? '✓ ' : '✗ ') }}{{ $check['label'] }}</div>@endforeach
                </details>
            @endforeach
        </div></div>
    </div>
    <div class="card"><div class="ch"><h2>Client settings</h2></div>
        <form class="pad" method="POST" action="{{ route('customer.workspaces.agency.seo.client.settings', [$agencyWorkspace->uid, $business->uid]) }}">@csrf
            <div class="scroll"><table class="mx"><thead><tr><th>Task</th><th>Override for this client</th></tr></thead><tbody>
                @foreach(\App\Library\AgencySeo\Permissions::TASKS as $key => [$label, $type])
                    <tr><td>{{ $label }}</td><td><select class="in" name="policies[{{ $key }}]" aria-label="{{ $label }}"><option value="">Agency default</option>
                        @foreach(\App\Library\AgencySeo\Permissions::allowed($key) as $v)<option value="{{ $v }}" @selected(($settings->policies[$key] ?? null) === $v)>{{ ['automatic' => 'Automatic', 'approve' => 'Require approval', 'disabled' => 'Disabled'][$v] }}</option>@endforeach
                    </select></td></tr>
                @endforeach
            </tbody></table></div>
            <label class="mgrow" style="margin-top:12px">Check tracked searches
                <select class="in" name="rank_cadence_days" aria-label="Rank check frequency" @disabled(! $maySpend)>
                    @foreach(\App\Library\Seo\Rank\AgencyRankCadence::CHOICES as $days => $label)<option value="{{ $days }}" @selected(($settings->rank_cadence_days ?? 7) === $days)>{{ $label }}</option>@endforeach
                </select></label>
            <label class="mgrow" style="margin-top:12px">Monthly spending cap for this client (USD) <input class="in" type="number" step="0.01" min="0" name="monthly_cap" value="{{ $settings->monthly_cap_micros !== null ? $settings->monthly_cap_micros / 1000000 : '' }}" @disabled(! $maySpend)></label>
            <button class="btn p" style="margin-top:12px">Save</button>
        </form>
    </div>
@elseif($tab === 'profile')
    <div class="card"><div class="ch"><h2>Google Business Profile</h2><span class="sp"></span><span class="pill {{ $row['google'] === 'Connected' ? 'g' : 'a' }}">{{ $row['google'] }}</span></div>
        <div class="list">
            @if($mirror)
                @foreach(['Name' => $mirror['title'] ?? null, 'Primary category' => $mirror['primary_category_name'] ?? null, 'Other categories' => implode(', ', (array) ($mirror['additional_category_names'] ?? [])), 'Phone' => $mirror['phone_primary'] ?? null, 'Website' => $mirror['website_uri'] ?? null] as $label => $value)
                    <div class="chk"><span class="mut" style="width:160px">{{ $label }}</span><span class="sp">{{ $value ?: '—' }}</span></div>
                @endforeach
            @else
                <div class="empty"><div class="mut">No current profile data. It is read once the profile is connected.</div></div>
            @endif
        </div>
        <div class="pad note">With your approval MotionGrove sends posts, photos, review replies, the description, website, phone, hours, services, an additional category and the booking link through Google's API, then reads them back. Primary category, business name, address, service areas, special hours and duplicate listings are changed by you on Google and are never marked done automatically.</div>
    </div>
    <div class="card"><div class="ch"><h2>Profile items</h2></div><div class="list">
        @forelse($by(['gbp']) as $t)<a class="chk" href="{{ $queueUrl }}#{{ $t->uid }}"><span class="sp">{{ $t->title }}</span>@include('customer.agency.seo._status', ['status' => $t->status])</a>@empty<div class="empty"><div class="mut">No profile items.</div></div>@endforelse
    </div></div>
@elseif($tab === 'rankings')
    <div class="card"><div class="ch"><h2>Tracked searches</h2></div>
        @if($keywords->isEmpty())
            <div class="empty"><div class="mut">No search is tracked yet. Approve the tracking package in Approvals.</div></div>
        @else
            <div class="scroll"><table><thead><tr><th>Search</th><th class="num">Map</th><th class="num">Change</th><th class="num">Website (organic)</th><th>History (old → new)</th><th>Checked</th></tr></thead><tbody>
                @foreach($keywords as $k)
                    <tr class="hov"><td>{{ $k['phrase'] }}@unless($k['tracking']) <span class="pill">Stopped</span>@endunless</td>
                        <td class="num">{{ $k['map'] ?? 'Not found' }}</td>
                        <td class="num">@if($k['map'] && $k['map_before'] && $k['map'] !== $k['map_before'])<span class="{{ $k['map'] < $k['map_before'] ? 'up' : 'dn' }}">{{ $k['map'] < $k['map_before'] ? '▲' : '▼' }} {{ abs($k['map_before'] - $k['map']) }}</span>@else — @endif</td>
                        <td class="num">{{ $k['organic'] ?? '—' }}</td>
                        <td>{{ implode(' → ', array_map(fn ($p) => $p ?? '×', $k['history'])) }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($k['checked'])->format('M j') }}</td></tr>
                @endforeach
            </tbody></table></div>
            <div class="pad note">These are city-level checks from the centre of the search area, not a map grid.</div>
        @endif
    </div>
    <div class="card"><div class="ch"><h2>Map grid</h2></div><div class="pad">
        @if($scan)
            @php $sum = \App\Library\AgencySeo\GeoScanner::summary($scan->points); $prev = $previous ? \App\Library\AgencySeo\GeoScanner::summary($previous->points) : null; @endphp
            <form method="GET" class="mgrow" style="margin-bottom:10px"><input type="hidden" name="tab" value="rankings">
                <select class="in" name="scan" aria-label="Scan" onchange="this.form.submit()">@foreach($scans as $s)<option value="{{ $s->id }}" @selected($s->id === $scan->id)>{{ $s->keyword }} · {{ $s->grid_size }}×{{ $s->grid_size }} · {{ $s->completed_at->format('M j, Y') }}</option>@endforeach</select></form>
            @include('customer.agency.seo._grid', ['scan' => $scan])
            <div class="mgrow sm" style="margin-top:10px">
                <span>Average <b>{{ $sum['average'] ?? '—' }}</b></span><span>Top 3 <b>{{ $sum['top3'] === null ? '—' : $sum['top3'].'%' }}</b></span>
                <span>Top 10 <b>{{ $sum['top10'] === null ? '—' : $sum['top10'].'%' }}</b></span><span>Visible <b>{{ $sum['found'] === null ? '—' : $sum['found'].'%' }}</b></span>
                @if($prev && $prev['top3'] !== null && $sum['top3'] !== null)<span class="mut">Top 3 was {{ $prev['top3'] }}% on {{ $previous->completed_at->format('M j') }}</span>@endif
            </div>
        @else
            <div class="empty"><div class="mut">No grid scan has been bought for this client.</div></div>
        @endif
        @if($geo['available'])
            <form method="POST" action="{{ route('customer.workspaces.agency.seo.client.scan', [$agencyWorkspace->uid, $business->uid]) }}" class="mgrow" style="margin-top:14px">@csrf
                <input class="in" name="keyword" required maxlength="100" placeholder="Search to scan" value="{{ $suggestions[0]['phrase'] ?? '' }}" aria-label="Search">
                <select class="in" name="size" aria-label="Grid">@foreach($geo['costs'] as $size => $cost)<option value="{{ $size }}" @selected($size === 5)>{{ $size }}×{{ $size }} · {{ \App\Library\AgencySeo\AgencyBudget::money($cost) }}</option>@endforeach</select>
                <select class="in" name="radius" aria-label="Radius">@foreach(\App\Library\AgencySeo\GeoScanner::RADII_KM as $r)<option value="{{ $r }}" @selected($r === 5)>{{ $r }} km radius</option>@endforeach</select>
                <button class="btn p">Prepare scan</button></form>
            <p class="note">Nothing is bought until you approve it in Approvals.</p>
        @else
            <div class="banner b" style="margin-top:12px"><span>Map-grid scans need a paid map provider and are switched off on this server. Nothing has been bought.</span></div>
        @endif
    </div></div>
    @if($trends !== [])
        <div class="card"><div class="ch"><h2>Visibility over time</h2></div><div class="scroll"><table><thead><tr><th>Search</th><th>Scan date</th><th>Grid</th><th class="num">Average</th><th class="num">Top 3</th><th class="num">Visible</th></tr></thead><tbody>
            @foreach($trends as $keyword => $series)@foreach($series as $point)<tr class="hov"><td>{{ $keyword }}</td><td>{{ \Illuminate\Support\Carbon::parse($point['date'])->format('M j, Y') }}</td><td>{{ $point['size'] }}×{{ $point['size'] }}</td><td class="num">{{ $point['summary']['average'] ?? '—' }}</td><td class="num">{{ $point['summary']['top3'] ?? '—' }}%</td><td class="num">{{ $point['summary']['found'] ?? '—' }}%</td></tr>@endforeach @endforeach
        </tbody></table></div></div>
    @endif
    <div class="card"><div class="ch"><h2>Google Search Console and Analytics (28 days)</h2></div><div class="pad">
        @if($traffic['clicks'] === null && $traffic['sessions'] === null)
            <div class="mut">Not connected. Connect them under Connections &amp; spending.</div>
        @else
            <div class="mgrow sm"><span>Clicks <b>{{ $traffic['clicks'] ?? '—' }}</b></span><span>Impressions <b>{{ $traffic['impressions'] ?? '—' }}</b></span><span>Average position <b>{{ $traffic['position'] ?? '—' }}</b></span><span>Organic sessions <b>{{ $traffic['sessions'] ?? '—' }}</b></span><span>Key events <b>{{ $traffic['conversions'] ?? '—' }}</b></span></div>
            @if($traffic['queries'] !== [])<div class="scroll"><table><thead><tr><th>Search</th><th class="num">Clicks</th><th class="num">Impressions</th><th class="num">Position</th></tr></thead><tbody>@foreach(array_slice($traffic['queries'], 0, 10) as $q)<tr class="hov"><td>{{ $q['item'] }}</td><td class="num">{{ $q['clicks'] }}</td><td class="num">{{ $q['impressions'] }}</td><td class="num">{{ $q['position'] ?? '—' }}</td></tr>@endforeach</tbody></table></div>@endif
        @endif
    </div></div>
@elseif($tab === 'website')
    <div class="card"><div class="ch"><h2>Website</h2><span class="sp"></span><span class="pill">{{ ['static' => 'Hosted site', 'builder' => 'MotionGrove website', 'external' => 'External website', 'none' => 'No website'][$facts['website']['type']] }}</span></div>
        @php $pages = collect($facts['website']['pages'])->map(fn ($p) => ['/'.$p['slug'], $p['seo_title'], $p['meta_description']])
            ->concat(collect($facts['website']['static'])->flatMap(fn ($s) => collect($s['pages'])->map(fn ($p) => ['/'.$p['slug'], $p['title'], $p['meta_description']]))); @endphp
        @if($pages->isNotEmpty())
            <div class="scroll"><table><thead><tr><th>Page</th><th>Search title</th><th>Description</th></tr></thead><tbody>
                @foreach($pages as [$path, $title, $meta])
                    <tr class="hov"><td>{{ $path }}</td><td style="white-space:normal">{{ $title ?: '—' }}</td><td><span class="pill {{ $meta ? 'g' : 'a' }}">{{ $meta ? 'Present' : 'Missing' }}</span></td></tr>
                @endforeach
            </tbody></table></div>
        @elseif($facts['website']['crawl'])
            <div class="pad">Last read-only crawl: {{ $facts['website']['crawl']['pages'] }} pages, {{ $facts['website']['crawl']['critical'] }} critical and {{ $facts['website']['crawl']['warnings'] }} warnings. External websites cannot be edited from MotionGrove.</div>
        @else
            <div class="empty"><div class="mut">{{ $facts['website']['type'] === 'none' ? 'No website is recorded for this business.' : 'This external website has not been crawled yet. Run the website audit from the client account.' }}</div></div>
        @endif
    </div>
    <div class="card"><div class="ch"><h2>Website items</h2></div><div class="list">
        @forelse($by(['web', 'citation']) as $t)<a class="chk" href="{{ $queueUrl }}#{{ $t->uid }}"><span class="sp">{{ $t->title }}</span>@include('customer.agency.seo._status', ['status' => $t->status])</a>@empty<div class="empty"><div class="mut">No website items.</div></div>@endforelse
    </div></div>
@elseif($tab === 'reviews')
    <div class="card"><div class="ch"><h2>Reviews</h2></div><div class="list">
        <div class="chk"><span class="sp">Google review link</span>@if($facts['reviews']['link'])<a class="btn s" href="{{ $facts['reviews']['link'] }}" target="_blank" rel="noopener noreferrer">Open</a>@else<span class="pill a">Missing</span>@endif</div>
        <div class="chk"><span class="sp">Review requests after completed events</span><span class="pill {{ $facts['reviews']['auto'] ? 'g' : 'a' }}">{{ $facts['reviews']['auto'] ? 'On' : 'Off' }}</span></div>
        <div class="chk"><span class="sp">Requests sent in the last 30 days</span><b>{{ $facts['reviews']['requests_30d'] }}</b></div>
        <div class="pad note">Only consented, subscribed contacts are asked, at most once per 90 days, without incentives or filtering.</div>
        @foreach($by(['review']) as $t)<a class="chk" href="{{ $queueUrl }}#{{ $t->uid }}"><span class="sp">{{ $t->title }}</span>@include('customer.agency.seo._status', ['status' => $t->status])</a>@endforeach
    </div></div>
@elseif($tab === 'competitors')
    <div class="card"><div class="ch"><h2>Competitors</h2></div>
        <div class="list">
            @forelse($competitors as $c)
                <form class="chk" method="POST" action="{{ route('customer.workspaces.agency.seo.client.competitor', [$agencyWorkspace->uid, $business->uid]) }}">@csrf
                    <input type="hidden" name="name" value="{{ $c->name }}"><input type="hidden" name="excluded" value="{{ $c->excluded ? 0 : 1 }}">
                    <span class="sp">{{ $c->name }} <span class="mut sm">{{ $c->domain }} · {{ ['scan' => 'seen in map scans', 'organic' => 'ranks for the same searches'][$c->source] ?? 'added by you' }}@if(isset($c->metrics['shared'])) · {{ $c->metrics['shared'] }} shared searches, average position {{ $c->metrics['avg_position'] ?? '—' }}@endif</span></span>
                    <button class="btn s">{{ $c->excluded ? 'Include again' : 'Not a competitor' }}</button></form>
            @empty
                <div class="empty"><div class="mut">No competitor is recorded. They are discovered from map-grid scans, or add one below.</div></div>
            @endforelse
        </div>
        <form class="pad mgrow" method="POST" action="{{ route('customer.workspaces.agency.seo.client.competitor', [$agencyWorkspace->uid, $business->uid]) }}">@csrf
            <input class="in" name="name" required maxlength="160" placeholder="Competitor name" aria-label="Competitor name"><input class="in" name="domain" maxlength="190" placeholder="Website (optional)" aria-label="Competitor website"><button class="btn p">Add</button></form>
    </div>
    @php
        $own = $settings->own_profile;
        $compared = $competitors->where('excluded', false)->filter(fn ($c) => isset($c->metrics['maps']))->sortByDesc(fn ($c) => $c->metrics['maps']['reviews'] ?? 0);
        $ownCategories = array_map(mb_strtolower(...), array_filter(array_merge([$own['category'] ?? null], $own['additional'] ?? [])));
        $theirs = $compared->flatMap(fn ($c) => array_filter(array_merge([$c->metrics['maps']['category'] ?? null], $c->metrics['maps']['additional'] ?? [])))
            ->countBy()->sortDesc()->reject(fn ($n, $category) => in_array(mb_strtolower($category), $ownCategories, true))->take(8);
    @endphp
    <div class="card" data-comparison><div class="ch"><h2>Categories and reviews compared</h2></div>
        @if($compared->isEmpty())
            <div class="pad note">Categories and reviews appear after a map-grid scan: it reads what Google Maps shows for you and for the businesses ranking above you.</div>
        @else
            <div class="scroll"><table><thead><tr><th>Business</th><th>Primary category</th><th class="num">Rating</th><th class="num">Reviews</th><th class="num">Against you</th></tr></thead><tbody>
                <tr><td><b>{{ $business->name }}</b></td><td>{{ $own['category'] ?? 'Not seen in a scan yet' }}</td><td class="num">{{ $own['rating'] ?? '—' }}</td><td class="num">{{ $own['reviews'] ?? '—' }}</td><td class="num">—</td></tr>
                @foreach($compared as $c)
                    @php $m = $c->metrics['maps']; $gap = isset($m['reviews'], $own['reviews']) ? $m['reviews'] - $own['reviews'] : null; @endphp
                    <tr><td>{{ $c->name }}</td><td>{{ $m['category'] ?? '—' }}</td><td class="num">{{ $m['rating'] ?? '—' }}</td><td class="num">{{ $m['reviews'] ?? '—' }}</td>
                        <td class="num">{{ $gap === null ? '—' : ($gap > 0 ? $gap.' more reviews' : ($gap < 0 ? abs($gap).' fewer' : 'the same')) }}</td></tr>
                @endforeach
            </tbody></table></div>
            @if($theirs->isNotEmpty())
                <div class="pad"><b>Categories competitors use that your listing was not seen with</b>
                    <div class="mgrow" style="margin-top:8px">@foreach($theirs as $category => $n)<span class="pill">{{ $category }} · {{ $n }}</span>@endforeach</div>
                    <p class="note">Add a category only when it describes what you really do.</p></div>
            @endif
        @endif
    </div>
    <div class="card"><div class="ch"><h2>Where competitors are ahead</h2></div><div class="pad">
        @php
            $ahead = [];
            if ($scan) {
                foreach ($scan->points as $p) {
                    foreach (json_decode((string) $p->getRawOriginal('competitors'), true) ?: [] as $c) {
                        if (is_array($c) && ($p->status !== 'found' || $c['position'] < $p->position)) { $ahead[$c['name']] = ($ahead[$c['name']] ?? 0) + 1; }
                    }
                }
                arsort($ahead);
                $ahead = array_diff_key($ahead, array_flip($competitors->where('excluded', true)->pluck('name')->all()));
            }
        @endphp
        @forelse(array_slice($ahead, 0, 8, true) as $name => $n)
            <div class="mgrow"><span class="sp">{{ $name }}</span><span>ahead at {{ $n }} of {{ $scan->points->count() }} points</span></div>
        @empty
            <div class="mut">A comparison needs a map-grid scan. Categories, reviews and authority comparisons need a competitor data provider, which is not connected.</div>
        @endforelse
    </div></div>
    @if($geoCompetitors !== [])
        <div class="card"><div class="ch"><h2>Map top three across recent scans</h2></div><div class="pad">
            @foreach($geoCompetitors as $g)<div class="mgrow"><span class="sp">{{ $g['name'] }}</span><span>in the top 3 at {{ $g['top3'] }} of {{ $g['points'] }} points</span></div>@endforeach
        </div></div>
    @endif
@elseif($tab === 'content')
    <div class="card"><div class="ch"><h2>Search ideas</h2></div>
        @if($suggestions === [])
            <div class="empty"><div class="mut">Add services and a city to the business to get search ideas.</div></div>
        @else
            <div class="scroll"><table><thead><tr><th>Search</th><th>Group</th><th class="num">Searches / month</th><th class="num">Difficulty</th><th class="num">Ads competition</th><th>Page that covers it</th><th>Tracked</th></tr></thead><tbody>
                @foreach($suggestions as $s)<tr class="hov"><td>{{ $s['phrase'] }}</td><td>{{ str_replace('_', ' ', $s['group']) }}</td>
                    @php $m = $metrics[mb_strtolower($s['phrase'])] ?? []; @endphp<td class="num">{{ $m['volume'] ?? '—' }}</td><td class="num">{{ $m['difficulty'] ?? '—' }}</td><td class="num">{{ $m['competition'] ?? '—' }}</td><td>{{ $s['page'] ?? 'No page yet' }}</td><td>{{ $s['tracked'] ? 'Yes' : 'No' }}</td></tr>@endforeach
            </tbody></table></div>
            <div class="pad note">Built from the business's own services and areas. {{ $metrics === [] ? 'Search volume and difficulty appear after keyword research is authorized under Connections & spending.' : 'Volume and difficulty are DataForSEO estimates.' }}</div>
        @endif
    </div>
    <div class="card"><div class="ch"><h2>30-day calendar</h2></div><div class="list">
        @forelse($contents as $c)<div class="chk"><span class="mut" style="width:70px">{{ $c->scheduled_for->format('M j') }}</span><span class="sp">{{ \App\Library\AgencySeo\Content\ContentTypes::label($c->type) }}: {{ $c->title }}</span><span class="pill {{ $c->published_at ? 'g' : 'a' }}">{{ $c->published_at ? 'Published' : 'Draft' }}</span></div>
        @empty<div class="empty"><div class="mut">Drafts are prepared at the next audit, once services and a city are recorded.</div></div>@endforelse
    </div></div>
    <div class="card"><div class="ch"><h2>Content items</h2></div><div class="list">
        @forelse($by(['content'])->concat($open->whereIn('rule_id', ['WEB-PAGE']))->unique('id') as $t)<a class="chk" href="{{ $queueUrl }}#{{ $t->uid }}"><span class="sp">{{ $t->title }}</span>@include('customer.agency.seo._status', ['status' => $t->status])</a>@empty<div class="empty"><div class="mut">No content items.</div></div>@endforelse
    </div></div>
@elseif($tab === 'connections')
    @include('customer.agency.seo._connections')
@else
    <div class="card">@include('customer.agency.seo._activity', ['items' => $activity])</div>
@endif
@endsection
