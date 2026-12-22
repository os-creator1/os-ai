@extends('customer.agency.seo._layout')
@section('seo-page', 'overview')
@section('seo-title', 'Client SEO')
@section('seo-sub', count($rows).' managed '.\Illuminate\Support\Str::plural('client', count($rows)))
@section('seo-actions')
    <div class="seg" aria-label="Date range">
        @foreach([7, 30, 90] as $d)<a class="{{ $days === $d ? 'on' : '' }}" href="{{ route('customer.workspaces.agency.seo.index', [$agencyWorkspace->uid, 'days' => $d, 'metric' => request('metric')]) }}">{{ $d }} days</a>@endforeach
    </div>
    <form method="POST" action="{{ route('customer.workspaces.agency.seo.audit', [$agencyWorkspace->uid]) }}">@csrf<button class="btn p">Run audit</button></form>
@endsection
@section('seo')
@if($capped)<div class="banner a"><span>Showing the first {{ \App\Library\LocalSeo\AgencySeoBoard::MAX_BUSINESSES }} clients by name.</span></div>@endif
@if($clients->isEmpty())
    <div class="card empty"><h2>No clients yet</h2><div class="mut">Clients you manage appear here automatically and are audited.</div>
        <a class="btn p" href="{{ route('customer.workspaces.clients.index', [$agencyWorkspace->uid]) }}">Go to Clients</a></div>
@else
    <div class="kpis" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr))">
        @foreach($kpis as $label => $kpi)
            <div class="kpi {{ in_array($label, ['Waiting for approval', 'Need attention'], true) && $kpi['value'] ? 'hot' : '' }}" data-kpi="{{ $label }}">
                <b>{{ $kpi['value'] ?? '—' }}</b><span>{{ $label }}</span>
                <span class="note">{{ $kpi['value'] === null ? 'Not measured yet' : $kpi['note'] }}</span>
            </div>
        @endforeach
    </div>
    <div class="g2">
        <div class="card">
            <div class="ch"><h2>Waiting for your approval</h2><span class="sp"></span><a class="btn s" href="{{ route('customer.workspaces.agency.seo.approvals', [$agencyWorkspace->uid]) }}">Open queue</a></div>
            <div class="list">
                @forelse($pending as $task)
                    <a class="chk" href="{{ route('customer.workspaces.agency.seo.approvals', [$agencyWorkspace->uid]) }}#{{ $task->uid }}">
                        @include('customer.agency.seo._avatar', ['business' => $task->business])
                        <span class="sp"><b>{{ $task->title }}</b><br><span class="mut sm">{{ $task->business->name }}</span></span>
                        @if($task->cost_micros > 0)<span class="pill a">{{ \App\Library\AgencySeo\AgencyBudget::money($task->cost_micros) }}</span>@endif
                    </a>
                @empty
                    <div class="empty"><div class="mut">Nothing is waiting.</div></div>
                @endforelse
            </div>
        </div>
        <div class="card">
            <div class="ch"><h2>Done today</h2></div>
            <div class="list">
                @forelse($recent as $a)
                    <div class="chk"><span class="ok">✓</span><span class="sp sm">{{ $a->message }}<br><span class="mut">{{ $a->occurred_at->format('g:i A') }}</span></span></div>
                @empty
                    <div class="empty"><div class="mut">No activity yet today.</div></div>
                @endforelse
            </div>
        </div>
    </div>

    @php
        $metrics = ['health' => 'SEO health', 'top3' => 'Top-3 searches', 'position' => 'Map position', 'visits' => 'Organic visits', 'enquiries' => 'Organic enquiries'];
        $metric = array_key_exists(request('metric'), $metrics) ? request('metric') : 'health';
        $series = $trends[$metric];
    @endphp
    <div class="card">
        <div class="ch"><h2>Performance</h2><span class="sp"></span>
            <div class="seg">@foreach($metrics as $key => $label)<a class="{{ $metric === $key ? 'on' : '' }}" href="{{ route('customer.workspaces.agency.seo.index', [$agencyWorkspace->uid, 'days' => $days, 'metric' => $key]) }}">{{ $label }}</a>@endforeach</div>
        </div>
        <div class="pad">@include('customer.agency.seo._chart', ['series' => $series, 'label' => $metrics[$metric]])</div>
    </div>

    <div class="card">
        <div class="ch"><h2>Needs you this week</h2></div>
        <div class="list">
            @php $open = collect($rows)->filter(fn ($row) => count($row['actions']) > 0); @endphp
            @forelse($open as $row)
                <div class="pad" data-client="{{ $row['business']->uid }}">
                    <a href="{{ route('customer.workspaces.agency.seo.client', [$agencyWorkspace->uid, $row['business']->uid]) }}"><b>{{ $row['business']->name }}</b></a>
                    <ul class="sm" style="margin:4px 0 0;padding-left:18px">
                        @foreach(array_slice($row['actions'], 0, 4) as $action)<li data-action="{{ $action['key'] }}">{{ $action['text'] }}</li>@endforeach
                        @if(count($row['actions']) > 4)<li class="mut">and {{ count($row['actions']) - 4 }} more</li>@endif
                    </ul>
                </div>
            @empty
                <div class="empty"><div class="mut">Nothing to do: every client is on track.</div></div>
            @endforelse
        </div>
    </div>

    @if($publishingEnabled && $drafts->isNotEmpty())
        <div class="card" data-section="google-drafts">
            <div class="ch"><h2>Google drafts waiting for approval ({{ $drafts->count() }})</h2></div>
            <form method="POST" action="{{ route('customer.workspaces.agency.seo.approve', [$agencyWorkspace->uid]) }}">@csrf
                <div class="list">
                    @foreach($drafts as $item)
                        <label class="chk"><input class="cb" type="checkbox" name="items[]" value="{{ $item->uid }}">
                            <span class="sp"><b>{{ $clients->get($item->business_id)['business']->name ?? '' }}</b>
                                <span class="mut">· {{ ['post' => 'Post', 'photo' => 'Photo', 'review_reply' => 'Review reply'][$item->kind] ?? $item->kind }}</span><br>
                                <span class="sm">{{ $item->kind === 'photo' ? ($item->asset?->alt_text ?: 'Website photo') : \Illuminate\Support\Str::limit((string) $item->body, 220) }}</span></span></label>
                    @endforeach
                </div>
                <div class="pad"><button class="btn p">Approve selected</button></div>
            </form>
        </div>
    @endif

    @include('customer.agency.seo._clients_table')
@endif
@endsection
