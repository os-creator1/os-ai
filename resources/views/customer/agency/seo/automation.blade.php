@extends('customer.agency.seo._layout')
@section('seo-page', 'automation')
@section('seo-title', 'Automation')
@section('seo-sub', 'What runs on its own, what waits for you, and what it may spend.')
@section('seo-actions')
    <form method="POST" action="{{ route('customer.workspaces.agency.seo.pause', [$agencyWorkspace->uid]) }}">@csrf<input type="hidden" name="pause" value="{{ $settings->paused_at ? 0 : 1 }}">
        <button class="btn {{ $settings->paused_at ? 'p' : 'd' }}">{{ $settings->paused_at ? 'Resume everything' : 'Pause everything' }}</button></form>
@endsection
@section('seo')
<form method="POST" action="{{ route('customer.workspaces.agency.seo.settings', [$agencyWorkspace->uid]) }}" style="display:flex;flex-direction:column;gap:18px">@csrf
    <div class="card">
        <label class="set"><div><b>Automation</b><span class="mut sm">Daily audits and preparation for every client.</span></div><input type="checkbox" class="tg" name="automation_enabled" value="1" @checked($settings->automation_enabled)></label>
        <label class="set"><div><b>Onboard new clients automatically</b><span class="mut sm">A newly linked client is audited without you doing anything.</span></div><input type="checkbox" class="tg" name="auto_onboard" value="1" @checked($settings->auto_onboard)></label>
    </div>
    <div class="card"><div class="ch"><h2>Permissions</h2></div><div class="scroll"><table class="mx">
        <thead><tr><th>Task</th><th>Automatic</th><th>Require approval</th><th>Disabled</th></tr></thead>
        <tbody>@foreach(\App\Library\AgencySeo\Permissions::TASKS as $key => [$label, $type])
            @php $value = \App\Library\AgencySeo\Permissions::decide($key, $settings->policies); $allowed = \App\Library\AgencySeo\Permissions::allowed($key); @endphp
            <tr><td>{{ $label }}</td>@foreach(['automatic', 'approve', 'disabled'] as $option)<td>
                @if(in_array($option, $allowed, true))<input type="radio" name="policies[{{ $key }}]" value="{{ $option }}" aria-label="{{ $label }}: {{ $option }}" @checked($value === $option)>@else<span class="mut">—</span>@endif
            </td>@endforeach</tr>
        @endforeach</tbody>
    </table></div><div class="pad note">Public changes, customer messages and spending can never be automatic.</div></div>
    <div class="card"><div class="ch"><h2>Budget</h2></div><div class="pad">
        @php $cap = $settings->monthly_cap_micros; $used = $cap ? min(100, (int) round(100 * $spend['total'] / max(1, $cap))) : null; @endphp
        <div class="mgrow"><span>Spent <b>{{ \App\Library\AgencySeo\AgencyBudget::money($spend['actual']) }}</b></span><span>Reserved <b>{{ \App\Library\AgencySeo\AgencyBudget::money($spend['reserved']) }}</b></span>
            @if($cap !== null)<span>Remaining <b>{{ \App\Library\AgencySeo\AgencyBudget::money(max(0, $cap - $spend['total'])) }}</b></span>@endif</div>
        @if($used !== null)<div class="bar" style="margin:8px 0"><i style="width:{{ $used }}%"></i></div>@if($used >= $settings->alert_threshold_percent)<div class="banner a"><span>Spending has reached {{ $used }}% of the agency cap.</span></div>@endif @endif
        <div class="mgrow" style="margin-top:10px">
            <label>Agency cap per month (USD) <input class="in" type="number" step="0.01" min="0" name="monthly_cap" value="{{ $cap !== null ? $cap / 1000000 : '' }}" @disabled(! $isOwner)></label>
            <label>Cap per client (USD) <input class="in" type="number" step="0.01" min="0" name="client_monthly_cap" value="{{ $settings->client_monthly_cap_micros !== null ? $settings->client_monthly_cap_micros / 1000000 : '' }}" @disabled(! $isOwner)></label>
            <label>Alert at (%) <input class="in" type="number" min="10" max="100" name="alert_threshold_percent" value="{{ $settings->alert_threshold_percent }}"></label>
        </div>
        <p class="note">When a cap is reached, paid work stops until next month or until you raise it. Only the agency owner changes caps.</p>
        <h3>Estimated monthly cost</h3>
        <div class="scroll"><table><thead><tr><th>Clients</th><th class="num">Rank tracking (20 searches, weekly)</th><th class="num">One 5×5 grid each, monthly</th><th class="num">Total</th></tr></thead><tbody>
            @foreach([5, 10, 25, 50, 100] as $n)
                @php $rank = $n * 20 * $perCheck * 5; $grid = $n * $geoCost; @endphp
                <tr><td>{{ $n }}</td><td class="num">{{ \App\Library\AgencySeo\AgencyBudget::money($rank) }}</td><td class="num">{{ \App\Library\AgencySeo\AgencyBudget::money($grid) }}</td><td class="num">{{ \App\Library\AgencySeo\AgencyBudget::money($rank + $grid) }}</td></tr>
            @endforeach
        </tbody></table></div>
        <p class="note">Estimates from this server's configured provider prices. Audits, recommendations, drafts and reports use no paid service.</p>
    </div></div>
    <div class="card"><div class="ch"><h2>Connections</h2></div><div class="list">
        @foreach(['Google publishing (posts, photos, replies)' => $publishingEnabled, 'Paid rank tracking' => $rankEnabled, 'Map-grid scans' => $geoAvailable, 'Google Search Console and Analytics 4 (OAuth client)' => $googleConfigured, 'Keyword and competitor data provider' => $researchAvailable] as $label => $on)
            <div class="chk"><span class="sp">{{ $label }}</span><span class="pill {{ $on ? 'g' : 'a' }}">{{ $on ? 'On' : 'Not connected' }}</span></div>
        @endforeach
    </div></div>
    <div><button class="btn p">Save settings</button></div>
</form>
@endsection
