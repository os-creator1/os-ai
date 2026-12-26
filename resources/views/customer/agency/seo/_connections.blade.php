{{-- Per-client data connections and standing authorizations. Nothing is bought or sent without one. --}}
@php
    $r = fn (string $name, array $more = []) => route('customer.workspaces.agency.seo.client.'.$name, array_merge([$agencyWorkspace->uid, $business->uid], $more));
    $money = fn (int $m) => \App\Library\AgencySeo\AgencyBudget::money($m);
@endphp
<div class="card"><div class="ch"><h2>Google data</h2></div><div class="list">
    @foreach(['search_console' => 'Search Console', 'analytics' => 'Analytics (GA4)'] as $product => $label)
        @php $g = $google[$product]; @endphp
        <div class="chk" data-connection="{{ $product }}">
            <span class="sp">{{ $label }}@if($g['selected'])<span class="mut sm"> · {{ $g['selected']->label }}{{ $g['selected']->last_synced_at ? ' · read '.\Illuminate\Support\Carbon::parse($g['selected']->last_synced_at)->diffForHumans() : '' }}</span>@endif
                @if($g['error'] ?? $g['selected']?->last_error)<span class="dn sm"> · {{ $g['error'] ?? $g['selected']->last_error }}</span>@endif</span>
            @if($g['connected'])
                <form method="POST" action="{{ $r('google.property', ['product' => $product]) }}" class="mgrow">@csrf
                    <select class="in" name="property" aria-label="{{ $label }} property">@foreach($g['properties'] as $p)<option value="{{ $p['id'] }}" @selected($g['selected']?->property_id === $p['id'])>{{ $p['label'] }}</option>@endforeach</select>
                    <button class="btn s" @disabled($g['properties'] === [])>Use this property</button></form>
                <form method="POST" action="{{ $r('google.disconnect', ['product' => $product]) }}">@csrf<button class="btn s">Disconnect</button></form>
            @elseif($googleConfigured)
                <a class="btn p s" href="{{ $r('google.connect', ['product' => $product]) }}">Connect</a>
            @else
                <span class="pill a">Server setup needed</span>
            @endif
        </div>
    @endforeach
    <div class="pad note">Read-only access. The Google account used must already have access to the client's Search Console site and Analytics property.</div>
</div></div>

<div class="card"><div class="ch"><h2>Recurring spending</h2></div>
    @unless($maySpend)<div class="pad note">Only the agency owner can authorize or change spending.</div>@endunless
    <div class="list">
        @foreach(['keyword_research' => ['Keyword research (monthly)', 'About '.$money($research['estimate']).' per run', $research['available']],
            'ai_content' => ['AI writing of drafts', 'At most about $0.07 per article and under $0.01 per post. Drafts are free without it.', \App\Library\AgencySeo\Content\AiWriter::enabled()]] as $kind => [$label, $hint, $available])
            @php $auth = $authorizations[$kind]; @endphp
            <div class="chk" data-authorization="{{ $kind }}">
                <span class="sp">{{ $label }}<span class="mut sm"> · {{ $hint }}{{ $available ? '' : ' · switched off on this server' }}</span>
                    @if($auth)<span class="sm up"> · authorized up to {{ $money($auth->max_monthly_micros) }} a month, {{ $money($spent[$kind]) }} used</span>@endif</span>
                @if($auth)
                    <form method="POST" action="{{ $r('revoke', ['kind' => $kind]) }}">@csrf<button class="btn s">Stop</button></form>
                    @if($kind === 'keyword_research' && $available)<form method="POST" action="{{ $r('research') }}">@csrf<button class="btn s">Run now</button></form>@endif
                @elseif($maySpend)
                    <form method="POST" action="{{ $r('authorize', ['kind' => $kind]) }}" class="mgrow">@csrf
                        <input class="in" type="number" step="0.10" min="0.10" name="max_monthly" value="{{ $kind === 'keyword_research' ? '0.50' : '2.00' }}" aria-label="Monthly maximum in USD">
                        <button class="btn p s">Authorize per month</button></form>
                @endif
            </div>
        @endforeach
    </div>
    @php $auth = $authorizations['geo_schedule']; @endphp
    <div class="pad" data-authorization="geo_schedule">
        <b>Scheduled map grid scans</b>
        @if($auth)
            <div class="mgrow sm"><span class="sp">{{ implode(', ', $auth->terms['keywords']) }} · {{ $auth->terms['size'] }}×{{ $auth->terms['size'] }} · {{ $auth->terms['radius'] }} km · {{ $auth->terms['frequency'] }} · at most {{ $money($auth->max_monthly_micros) }} a month, {{ $money($spent['geo_schedule']) }} used @if($auth->last_error) · <span class="dn">{{ $auth->last_error }}</span>@endif</span>
                <form method="POST" action="{{ $r('revoke', ['kind' => 'geo_schedule']) }}">@csrf<button class="btn s">Stop</button></form></div>
        @elseif($geo['available'] && $maySpend)
            <form method="POST" action="{{ $r('authorize', ['kind' => 'geo_schedule']) }}" class="mgrow">@csrf
                <input class="in" name="keywords" required value="{{ collect($suggestions)->take(2)->pluck('phrase')->implode(', ') }}" aria-label="Searches, comma separated">
                <select class="in" name="size" aria-label="Grid">@foreach($geo['costs'] as $size => $cost)<option value="{{ $size }}" @selected($size === 5)>{{ $size }}×{{ $size }} · {{ $money($cost) }} per search per scan</option>@endforeach</select>
                <select class="in" name="radius" aria-label="Radius">@foreach(\App\Library\AgencySeo\GeoScanner::RADII_KM as $km)<option value="{{ $km }}" @selected($km === 5)>{{ $km }} km</option>@endforeach</select>
                <select class="in" name="frequency" aria-label="How often"><option value="monthly">Monthly</option><option value="weekly">Weekly</option></select>
                <button class="btn p s">Authorize scheduled scans</button></form>
        @else
            <div class="mut sm">{{ $geo['available'] ? 'Only the agency owner can schedule scans.' : 'Map-grid scans are switched off on this server. Nothing is bought.' }}</div>
        @endif
    </div>
</div>

<div class="card"><div class="ch"><h2>Monthly report by email</h2></div><div class="pad" data-authorization="report_email">
    @if($authorizations['report_email'])
        <div class="mgrow"><span class="sp">Sends to {{ implode(', ', $authorizations['report_email']->terms['recipients']) }}{{ \App\Library\AgencySeo\ReportDelivery::enabled() ? '' : ' · email delivery is switched off on this server' }}</span>
            <form method="POST" action="{{ $r('revoke', ['kind' => 'report_email']) }}">@csrf<button class="btn s">Stop</button></form></div>
    @elseif($maySpend)
        <form method="POST" action="{{ $r('authorize', ['kind' => 'report_email']) }}" class="mgrow">@csrf
            <input class="in" name="recipients" required placeholder="client@example.com" aria-label="Recipient email addresses"><label class="chk"><input type="checkbox" class="cb" name="client_recipients" value="1"><span class="sp">These addresses are the client's own (required to include their Google figures)</span></label><button class="btn p s">Authorize monthly email</button></form>
        <div class="note">Nothing is sent until you do this.</div>
    @else
        <div class="mut sm">Only the agency owner can authorize email delivery.</div>
    @endif
</div></div>
