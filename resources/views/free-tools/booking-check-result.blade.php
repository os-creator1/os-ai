@extends('free-tools.layout')

@section('content')
@php
    $r = $result;
    $input = $tool['input'];
    $isOpen = $tool['open'];
@endphp
<div class="dg">
<div class="res" data-result="{{ $r['key'] }}">
    <div class="top"><span class="eyebrow" style="color:#E8A49C">Our read on what to fix first</span><h2>{{ $r['title'] }}</h2></div>
    <div class="blk"><b class="h">Why this came up</b><p>{{ $r['why'] }}</p></div>
    <div class="blk"><b class="h">What to do first, this week</b><p>{{ $r['action'] }}</p></div>
    <div class="blk">
        <form class="tool" method="post" action="{{ $ft->url('booking-check') }}" data-tool="{{ $r['tool'] }}">
            @csrf
            @foreach ($answers as $i => $value)<input type="hidden" name="a[{{ $i }}]" value="{{ $value }}">@endforeach
            <input type="hidden" name="focus" value="{{ $focus }}">
            <input type="hidden" name="story" value="{{ $story }}">
            <input type="hidden" name="tie" value="{{ request()->input('tie') }}">
            <span class="kind {{ $r['toolKind'] === 'Instant tool' ? 'k-i' : 'k-m' }}">{{ $r['toolKind'] }} · free</span>
            <b>{{ $r['toolLabel'] }}</b>
            <p>{{ $r['toolText'] }}</p>
            @if ($r['tool'] === 'local')
                <a class="btnx" href="{{ $localUrl }}" style="text-decoration:none">Request a local search review</a>
            @else
                <input type="hidden" name="open_tool" value="1">
                <button class="btnx" type="submit">{{ $isOpen ? 'Update' : $r['toolLabel'] }}</button>
            @endif
            @if ($isOpen && $r['tool'] === 'quote')
                <div class="mini"><label class="lbl2">Customer's first name<input class="inp2" name="t[name]" value="{{ $input['name'] ?? '' }}" placeholder="Dana"></label><label class="lbl2">Event and date<input class="inp2" name="t[event]" value="{{ $input['event'] ?? '' }}" placeholder="holiday party on Dec 17"></label></div>
                <label class="lbl2">One question they probably have<input class="inp2" name="t[question]" value="{{ $input['question'] ?? '' }}" placeholder="whether the logo can go on the prints"></label>
                <div class="out">{{ $tool['output'] }}</div>
                <span class="note">Edit it to sound like you, then send it from your phone or email.</span>
            @elseif ($isOpen && $r['tool'] === 'first')
                <label class="lbl2">Your business name<input class="inp2" name="t[business]" value="{{ $input['business'] ?? '' }}" placeholder="Northside Photo Booth"></label>
                <div class="out">{{ $tool['output'] }}</div>
                <span class="note">Promise only what you can keep: the time you'll send options, not the price or the date.</span>
            @elseif ($isOpen && $r['tool'] === 'profit')
                <div class="mini">
                    <label class="lbl2">Price charged ($)<input class="inp2" inputmode="decimal" name="t[price]" value="{{ $input['price'] ?? '' }}"></label>
                    <label class="lbl2">Attendant hours incl. setup<input class="inp2" inputmode="decimal" name="t[hours]" value="{{ $input['hours'] ?? '' }}"></label>
                    <label class="lbl2">Attendant cost per hour ($)<input class="inp2" inputmode="decimal" name="t[rate]" value="{{ $input['rate'] ?? '' }}"></label>
                    <label class="lbl2">Travel, prints, other ($)<input class="inp2" inputmode="decimal" name="t[costs]" value="{{ $input['costs'] ?? '' }}"></label>
                </div>
                <div class="out">{{ $tool['output'] }}</div>
            @elseif ($isOpen && $r['tool'] === 'page')
                <span class="lbl2">Tick what your booking page already has</span>
                @foreach (\App\Library\FreeTools\InstantTools::CHECKLIST as $i => $check)
                    <label class="opt{{ in_array($i, $tool['ticked'], true) ? ' on' : '' }}"><input class="opt-in" type="checkbox" name="ck[]" value="{{ $i }}" @checked(in_array($i, $tool['ticked'], true))><span class="rd"></span><span>{{ $check }}</span></label>
                @endforeach
                <div class="out">{{ $tool['output'] }}</div>
            @elseif ($isOpen && $r['tool'] === 'track')
                <table class="trk"><thead><tr>@foreach (\App\Library\FreeTools\InstantTools::TRACKER_COLUMNS as $col)<th>{{ $col }}</th>@endforeach</tr></thead>
                <tbody>@for ($n = 1; $n <= 5; $n++)<tr><td>{{ $n }}</td>@for ($c = 1; $c < count(\App\Library\FreeTools\InstantTools::TRACKER_COLUMNS); $c++)<td></td>@endfor</tr>@endfor</tbody></table>
                <span class="note">Copy it into a notebook or spreadsheet. Rows 6 to 10 continue the same way.</span>
            @endif
        </form>
    </div>
    @if ($r['showAdsReview'])
        <div class="blk"><div class="tool2"><span style="display:flex;flex-direction:column;gap:6px"><span class="kind k-m">Prepared by Matt · for current advertisers</span><b>You mentioned ads. Want them reviewed?</b><a href="{{ $adsUrl }}" style="font-weight:700">Request a Google Ads review</a></span></div></div>
    @endif
    <div class="blk"><b class="h">Keep this result</b>
        <button class="btnl noprint" type="button" onclick="window.print()" style="align-self:flex-start">Print or save this result</button>
        @if ($bookUrl)
            <div style="display:flex;flex-direction:column;gap:6px"><a class="btn" data-cta="consultation" href="{{ $bookUrl }}" style="font-size:17px;font-weight:700">{{ $r['offer'] }} →</a><span style="font-size:15px;line-height:1.5;color:#4A4340">{{ $r['offerText'] }}</span></div>
        @endif
    </div>
</div>
<a class="btnl" href="{{ $checkUrl }}" style="align-self:flex-start">Change my answers</a>
</div>
@endsection
