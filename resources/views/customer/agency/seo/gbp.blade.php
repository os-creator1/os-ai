@extends('customer.agency.seo._layout')
@section('seo-page', 'gbp')
@section('seo-title', 'Google profiles')
@section('seo-sub', 'Every client\'s Google Business Profile: health, what runs on its own, and what needs you.')
@section('seo-actions')
    <a class="btn q" href="{{ route('customer.workspaces.agency.seo.gbp.prepare-form', [$agencyWorkspace->uid]) }}">Prepare for several clients</a>
    <a class="btn p" href="{{ route('customer.workspaces.agency.seo.approvals', [$agencyWorkspace->uid]) }}">Open approvals</a>
@endsection
@section('seo')
    <style>.mgseo select.in,.mgseo input.in{max-width:100%}.mgseo form label{max-width:100%}</style>
    @unless($publishingEnabled && $writesEnabled)
        <div class="banner a"><span><b>Nothing can be sent to Google yet.</b>
            {{ $publishingEnabled ? '' : 'Google publishing is switched off on this server.' }} {{ $writesEnabled ? '' : 'Profile editing is switched off on this server.' }}
            You can still prepare and review.</span></div>
    @endunless
    @unless($autopilotAvailable)<div class="banner b"><span>{{ \App\Library\GbpAutopilot\Authorizations::NOT_AVAILABLE }}</span></div>@endunless
    @unless($autopilotEnabled)
        <div class="banner b"><span>Autopilot is switched off on this server, so every change waits for a person whatever the mode says.</span></div>
    @endunless

    <div class="kpis">
        @foreach([
            ['', $rows->count(), 'Clients', false],
            ['operational', $rows->where('operational', true)->count(), 'Running on Autopilot', false],
            ['attention', $rows->where('attention', true)->count(), 'Need attention', true],
            ['approval', $rows->sum('pending'), 'Waiting for approval', true],
            ['reviews', $rows->sum('unanswered'), 'Unanswered reviews', true],
            ['scheduled', $rows->filter(fn ($r) => $r['scheduled'] > 0)->count(), 'With scheduled posts', false],
            ['declining', $rows->where('declining', true)->count(), 'Declining', true],
            ['manual', $rows->filter(fn ($r) => $r['cannot_run'] !== null)->count(), 'Not automatic', false],
        ] as [$key, $count, $label, $hot])
            <a class="kpi {{ $hot && $count ? 'hot' : '' }}" href="{{ route('customer.workspaces.agency.seo.gbp', [$agencyWorkspace->uid]) }}{{ $key === '' ? '' : '?show='.$key }}" @if($show === $key) aria-current="true" @endif><b>{{ $count }}</b><span>{{ $label }}</span></a>
        @endforeach
    </div>

    @if($recent->isNotEmpty())
        <div class="card"><div class="ch"><h2>Published recently</h2></div><div class="list">
            @foreach($recent as $item)
                <div class="chk"><span class="sp">{{ $businesses[$item->business_id]->name }} · {{ ['post' => 'Post', 'photo' => 'Photo', 'review_reply' => 'Review reply'][$item->kind] ?? $item->kind }}</span>
                    <span class="mut sm">{{ $item->published_at->format('M j') }}</span></div>
            @endforeach
        </div></div>
    @endif

    <form method="POST" action="{{ route('customer.workspaces.agency.seo.gbp.bulk', [$agencyWorkspace->uid]) }}" class="card">@csrf
        <div class="ch"><h2>Clients</h2></div>
        @if($shown->isEmpty())
            <div class="empty">{{ $rows->isEmpty() ? 'No client is linked to this agency yet.' : 'No client matches this filter.' }}</div>
        @else
            <div class="scroll"><table data-table="gbp">
                <thead><tr><th><input type="checkbox" class="cb" data-check-all="gbp" aria-label="Select all shown clients"></th><th data-sort>Client</th><th data-sort>Mode</th><th>Needs attention</th>
                    <th data-sort class="num">Profile complete</th><th data-sort class="num">To approve</th><th data-sort class="num">Reviews waiting</th><th data-sort class="num">Changed on Google</th><th data-sort class="num">Failed (30 days)</th><th>Next post</th></tr></thead>
                <tbody>@foreach($shown as $row)
                    <tr class="hov">
                        <td><input type="checkbox" class="cb" name="clients[]" value="{{ $row['business']->uid }}" data-check="gbp" aria-label="Select {{ $row['business']->name }}"></td>
                        <td><a href="{{ route('customer.workspaces.agency.seo.gbp.client', [$agencyWorkspace->uid, $row['business']->uid]) }}">{{ $row['business']->name }}</a></td>
                        <td data-v="{{ $row['mode'] }}"><span class="pill {{ $row['mode'] === 'autopilot' ? 'g' : ($row['mode'] === 'manual' ? 'a' : 'b') }}">{{ ucfirst($row['mode']) }}</span>
                            @if($row['paused'])<span class="pill r">Paused</span>@endif
                            @if($row['mode'] === 'autopilot' && ! $row['autopilot'])<span class="pill a">Not authorized</span>@endif</td>
                        <td style="min-width:240px">
                            @if($row['issues'] === [])<span class="pill g">Nothing</span>@else
                                <details><summary>{{ \Illuminate\Support\Str::limit($row['issues'][0]['text'], 70) }}@if(count($row['issues']) > 1) (+{{ count($row['issues']) - 1 }})@endif</summary>
                                    <ul class="sm">@foreach($row['issues'] as $issue)<li>{{ $issue['text'] }} <span class="mut">{{ $issue['fix'] }}</span></li>@endforeach</ul></details>
                            @endif
                            @if($row['cannot_run'] && $row['cannot_run'] !== ($row['issues'][0]['text'] ?? null))<div class="mut sm">{{ $row['cannot_run'] }}</div>@endif
                        </td>
                        <td class="num" data-v="{{ $row['of'] ? $row['done'] / $row['of'] : -1 }}">{{ $row['read'] ? $row['done'].' of '.$row['of'] : 'Not read yet' }}</td>
                        <td class="num">{{ $row['pending'] }}</td><td class="num">{{ $row['unanswered'] }}</td><td class="num">{{ $row['changes'] }}</td><td class="num">{{ $row['failed'] }}</td>
                        <td style="white-space:nowrap">{{ $row['next']?->format('D M j') ?? 'None' }}@if($row['declining']) <span class="pill r">Declining</span>@endif</td>
                    </tr>
                @endforeach</tbody>
            </table></div>
            <div class="pad" data-pager="gbp"><div class="mgrow"><span class="mut sm" data-count></span><span class="sp"></span><button type="button" class="btn s q" data-prev>Previous</button><button type="button" class="btn s q" data-next>Next</button></div></div>
            <div class="pad" style="border-top:1px solid var(--line2)">
                <b>Change the ticked clients</b>
                <div class="mgrow" style="margin-top:8px">
                    <label>Mode <select class="in" name="mode">@foreach(\App\Library\GbpAutopilot\GbpSettings::MODES as $key => $label)<option value="{{ $key }}" @selected($key === 'assisted')>{{ $label }}</option>@endforeach</select></label>
                </div>
                @if($isOwner)
                    <details style="margin-top:8px"><summary>For Autopilot: what may run without a separate approval</summary>
                        @foreach(\App\Library\GbpAutopilot\Authorizations::OPERATIONS as $key => [$label])
                            <label class="chk"><input type="checkbox" class="cb" name="operations[]" value="{{ $key }}"><span class="sp">{{ $label }}</span></label>
                        @endforeach
                        <label style="display:block">How the clients agreed <input class="in" name="consent_note" maxlength="300" style="width:100%" placeholder="e.g. Service agreements signed 3 March, kept in the client folder"></label>
                        <label class="chk"><input type="checkbox" class="cb" name="confirmed" value="1"><span class="sp">Each ticked client has specifically agreed to these automatic actions on their Google profile.</span></label>
                        <p class="note">Profile details (name, address, categories, hours, phone, website) are never changed without approval.</p>
                    </details>
                @endif
                <div style="margin-top:10px"><button class="btn p">Apply to ticked clients</button></div>
            </div>
        @endif
    </form>
    {{ $shown->links() }}

    <div class="card">
        <div class="ch"><h2>Publishing calendar</h2></div>
        @if($calendar->isEmpty())
            <div class="empty">No post is planned in the next 30 days.</div>
        @else
            <div class="scroll"><table><thead><tr><th>Date</th><th>Client</th><th>Post</th><th>Status</th></tr></thead><tbody>
                @foreach($calendar as $entry)
                    <tr><td style="white-space:nowrap">{{ $entry['date']->format('D M j') }}</td><td>{{ $entry['client'] }}</td><td>{{ \Illuminate\Support\Str::limit($entry['text'], 110) }}</td>
                        <td><span class="pill {{ ['published' => 'g', 'failed' => 'r', 'approved' => 'b', 'sending' => 'b'][$entry['state']] ?? 'a' }}">{{ ucfirst($entry['state']) }}</span></td></tr>
                @endforeach
            </tbody></table></div>
        @endif
    </div>

    @if($failed->isNotEmpty())
        <div class="card"><div class="ch"><h2>Not published</h2></div><div class="list">
            @foreach($failed as $item)
                <div class="chk"><span class="sp">{{ $businesses[$item->business_id]->name }} · {{ ['post' => 'Post', 'photo' => 'Photo', 'review_reply' => 'Review reply'][$item->kind] ?? $item->kind }}</span>
                    <span class="mut sm">{{ str_replace('_', ' ', (string) $item->failure_reason) ?: 'Google refused it' }}</span></div>
            @endforeach
        </div></div>
    @endif

    <form method="POST" action="{{ route('customer.workspaces.agency.seo.gbp.defaults', [$agencyWorkspace->uid]) }}" class="card">@csrf
        <div class="ch"><h2>Defaults for every client</h2></div>
        <div class="pad">
            <div class="mgrow"><label>New clients start in <select class="in" name="mode">
                @foreach(['assisted' => 'Assisted', 'manual' => 'Manual'] as $key => $label)<option value="{{ $key }}" @selected(($defaults['mode'] ?? 'assisted') === $key)>{{ $label }}</option>@endforeach
            </select></label></div>
            <div style="margin-top:10px">@include('customer.agency.seo._gbp-preferences', ['values' => $defaults])</div>
            <div style="margin-top:10px"><button class="btn p">Save defaults</button></div>
        </div>
    </form>

    <div class="card"><div class="ch"><h2>Running cost</h2></div><div class="pad note">
        Google does not charge for the Business Profile APIs; they are limited by quota. Posts, replies and checks are written from templates at no cost.
        Optional AI rewriting and map-grid scans are paid, only run after their own authorization, and their estimates and caps are on the Automation screen.
    </div></div>
@endsection
