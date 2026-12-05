{{-- The mini site frame shared by both first-build screens. `$draft` null = nothing written yet, so the content is skeleton, never invented text. --}}
@php
    $siteHost = $website->activePrimaryDomain()?->domain ?? request()->getHost();
    $sitePhone = trim((string) ($business->phone ?? ''));
    $siteName = (string) ($website->name ?: $business->name);
    $hero = $draft['hero'] ?? null;
    $navTitles = $draft['page_titles'] ?? [];
    $cards = $draft['cards'] ?? [];
@endphp
<div class="fb-site" @if ($draft === null) aria-hidden="true" @endif>
    <div class="fb-chrome"><i></i><i></i><i></i><span>{{ $siteHost }}</span></div>
    @if ($sitePhone !== '')
        <div class="fb-bar">CALL {{ $sitePhone }} <em>CALL US &rarr;</em></div>
    @endif
    <div class="fb-nav">
        <b>{{ $siteName }}</b>
        <span>Home</span>
        @foreach (array_slice($navTitles, 0, 2) as $navTitle)
            <span class="fb-nav-link">{{ $navTitle }}</span>
        @endforeach
        @if ($sitePhone !== '')<span class="fb-nav-cta">Call us</span>@endif
    </div>
    <div class="fb-hero">
        @if ($hero !== null && $hero['heading'] !== null)
            <b>{{ $hero['heading'] }}</b>
            @if ($hero['subheading'] !== null)<span>{{ $hero['subheading'] }}</span>@endif
            @if ($hero['cta'] !== null)<span class="fb-hero-cta">{{ $hero['cta'] }}</span>@endif
        @else
            <div class="skl" style="height:20px;width:64%"></div>
            <div class="skl" style="height:10px;width:48%"></div>
            <div class="skl" style="height:24px;width:92px;border-radius:2px"></div>
        @endif
    </div>
    <div class="fb-cards">
        @if ($draft !== null)
            @foreach ($cards as $card)
                <div class="fb-card"><div></div><b>{{ $card['name'] }}</b>@if ($card['note'] !== null)<span>{{ $card['note'] }}</span>@endif</div>
            @endforeach
        @else
            @for ($i = 0; $i < 3; $i++)
                <div class="fb-card"><div class="skl" style="height:64px;border-radius:8px"></div><div class="skl" style="height:9px;width:80%"></div><div class="skl" style="height:9px;width:55%"></div></div>
            @endfor
        @endif
    </div>
</div>
