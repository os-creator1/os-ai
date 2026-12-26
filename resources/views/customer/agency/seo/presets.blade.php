@extends('customer.agency.seo._layout')
@section('seo-page', 'presets')
@section('seo-title', 'Presets')
@section('seo-sub', 'Set up many clients with one approval, after seeing what it will cost.')
@section('seo')
@php $money = fn (int $m) => \App\Library\AgencySeo\AgencyBudget::money($m);
    $grids = fn (array $p) => $p['grid_keywords'].' '.$p['grid_frequency'].' '.$p['grid_size'].'×'.$p['grid_size'].' grids'; @endphp
<div class="card"><div class="ch"><h2>What each preset does</h2></div><div class="scroll"><table>
    <thead><tr><th>Preset</th><th>Tracked searches</th><th>Map grids</th><th>Research</th><th class="num">Estimate per client a month</th></tr></thead><tbody>
    @foreach($definitions as $key => $p)
        <tr><td><b>{{ $p['label'] }}</b></td><td>{{ $p['keywords'] }}, weekly</td><td>{{ $grids($p) }}</td>
            <td>Keywords and {{ $p['competitors'] }} competitors, monthly</td><td class="num">{{ $money($estimates[$key]['total']) }}</td></tr>
    @endforeach
</tbody></table></div><div class="pad note">Every preset also prepares content and monthly reports automatically. Publishing still waits for your approval. AI drafting is optional and adds up to {{ $money($aiEstimate) }} per client. Estimates are upper bounds at provider list prices.</div></div>

<form class="card" method="GET" action="{{ route('customer.workspaces.agency.seo.presets', [$agencyWorkspace->uid]) }}">
    <div class="ch"><h2>Assign to clients</h2></div>
    @if($clients->isNotEmpty())
        <div class="pad note">
            <a href="{{ route('customer.workspaces.agency.seo.presets', [$agencyWorkspace->uid, 'all' => 1]) }}" data-select-all>Select all {{ $clients->count() }}</a>
            · <a href="{{ route('customer.workspaces.agency.seo.presets', [$agencyWorkspace->uid]) }}">Clear</a>
        </div>
    @endif
    <div class="list">
        @forelse($clients as $row)
            @php $c = $assigned->get($row['business']->id); @endphp
            <label class="chk"><input type="checkbox" name="clients[]" value="{{ $row['business']->uid }}" @checked(in_array($row['business']->uid, $selected, true))>
                <span class="sp">{{ $row['business']->name }}
                    @if($c?->preset_pending)<span class="mut sm">@foreach($c->preset_pending as $what => $why) {{ $what }}: {{ $why }}@endforeach</span>@endif</span>
                <span class="pill {{ $c?->preset ? ($c->preset_pending ? 'a' : 'g') : '' }}">{{ $c?->preset ? ($definitions[$c->preset]['label'] ?? $c->preset) : 'No preset' }}</span></label>
        @empty
            <div class="empty"><div class="mut">No clients are linked yet.</div></div>
        @endforelse
    </div>
    <div class="pad mgrow">
        <label>Preset <select class="in" name="preset" required>@foreach($definitions as $key => $p)<option value="{{ $key }}" @selected(($preview['preset'] ?? 'standard') === $key)>{{ $p['label'] }}</option>@endforeach</select></label>
        <label><input type="checkbox" name="ai" value="1" @checked($preview['ai'] ?? false)> AI drafting</label>
        <label><input type="checkbox" name="email" value="1" @checked($preview['email'] ?? false)> Email the monthly report to the client</label>
        <button class="btn">Preview cost</button>
    </div>
    <div class="pad note">Currently estimated for clients with a preset: <b>{{ $money($committed) }}</b> a month. Your limit: <b>{{ $money($limit) }}</b> (platform maximum for your agency {{ $money($platformLimit) }}).</div>
</form>

@if($preview)
    <form class="card" method="POST" action="{{ route('customer.workspaces.agency.seo.presets.activate', [$agencyWorkspace->uid]) }}" data-preview>@csrf
        <div class="ch"><h2>Estimated spending before you activate</h2></div>
        <div class="pad">
            <div class="scroll"><table class="est"><tbody>
                @foreach(['rank' => 'Rank checks', 'grids' => 'Map grids', 'research' => 'Keyword and competitor research', 'ai' => 'AI drafting (maximum)'] as $line => $label)
                    <tr><td>{{ $label }}, per client</td><td class="num">{{ $money($preview['each'][$line]) }}</td></tr>
                @endforeach
                <tr><td><b>Per client a month</b></td><td class="num"><b>{{ $money($preview['each']['total']) }}</b></td></tr>
                <tr><td>{{ $preview['chosen']->count() }} selected {{ \Illuminate\Support\Str::plural('client', $preview['chosen']->count()) }}</td><td class="num">{{ $money($preview['each']['total'] * $preview['chosen']->count()) }}</td></tr>
                <tr><td>Other clients that already have a preset</td><td class="num">{{ $money($preview['others']) }}</td></tr>
                <tr><td><b>Estimated agency total a month</b></td><td class="num"><b data-total>{{ $money($preview['total']) }}</b></td></tr>
            </tbody></table></div>
            <p class="note">Each selected client gets a monthly spending cap of {{ $money($preview['cap']) }}. Nothing is bought until you activate.</p>
            @if($preview['total'] > $limit)
                <div class="banner r"><span>This is above your limit of {{ $money($limit) }}. Raise the agency cap under Automation, or ask the platform owner to raise the platform maximum.</span></div>
            @elseif($isOwner)
                <input type="hidden" name="preset" value="{{ $preview['preset'] }}"><input type="hidden" name="expected_total" value="{{ $preview['total'] }}">
                <input type="hidden" name="ai" value="{{ $preview['ai'] ? 1 : 0 }}"><input type="hidden" name="email" value="{{ $preview['email'] ? 1 : 0 }}">
                @foreach($preview['chosen'] as $row)<input type="hidden" name="clients[]" value="{{ $row['business']->uid }}">@endforeach
                <label class="mgrow"><input type="checkbox" name="confirm" value="1" required> I approve this recurring spending.</label>
                <button class="btn p" style="margin-top:10px">Activate</button>
            @else
                <div class="note">Only the agency owner can activate.</div>
            @endif
        </div>
    </form>
@endif

@if($assigned->whereNotNull('preset')->isNotEmpty() && $isOwner)
    <form class="card" method="POST" action="{{ route('customer.workspaces.agency.seo.presets.remove', [$agencyWorkspace->uid]) }}">@csrf
        <div class="pad mgrow"><label>Remove the preset from <select class="in" name="client">
            @foreach($clients as $row)@if($assigned->get($row['business']->id)?->preset)<option value="{{ $row['business']->uid }}">{{ $row['business']->name }}</option>@endif @endforeach
        </select></label><button class="btn d">Remove and stop its spending</button></div>
    </form>
@endif

<form class="card" method="POST" action="{{ route('customer.workspaces.agency.seo.presets.policy', [$agencyWorkspace->uid]) }}">@csrf
    <div class="ch"><h2>New clients</h2></div>
    <div class="pad mgrow">
        <label>Give newly linked clients <select class="in" name="preset" @disabled(! $isOwner)><option value="">No preset</option>@foreach($definitions as $key => $p)<option value="{{ $key }}" @selected(($policy['preset'] ?? '') === $key)>{{ $p['label'] }}</option>@endforeach</select></label>
        <label>Up to, per client a month (USD) <input class="in" type="number" step="0.01" min="0" name="max_client" value="{{ $policy ? $policy['max_client_micros'] / 1000000 : '' }}" @disabled(! $isOwner)></label>
        <label>And all preset clients up to (USD) <input class="in" type="number" step="0.01" min="0" name="max_agency" value="{{ $policy ? $policy['max_agency_micros'] / 1000000 : '' }}" @disabled(! $isOwner)></label>
        <label><input type="checkbox" name="ai" value="1" @checked($policy['ai'] ?? false) @disabled(! $isOwner)> AI drafting</label>
        <label><input type="checkbox" name="email" value="1" @checked($policy['email'] ?? false) @disabled(! $isOwner)> Email reports</label>
        @if($isOwner)<button class="btn p">Save approval</button>@endif
    </div>
    <div class="pad note">Applies only to clients linked after you save it. A client that does not fit both amounts is left without a preset and says why.</div>
</form>
@endsection
