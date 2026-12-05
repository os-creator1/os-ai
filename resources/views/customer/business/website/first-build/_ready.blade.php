@php
    $confetti = [
        ['left' => '6%', 'top' => '30px', 'w' => 10, 'h' => 16, 'c' => '#B4514A', 'r' => 20], ['left' => '14%', 'top' => '110px', 'w' => 8, 'h' => 8, 'c' => '#D9A441', 'r' => 0],
        ['left' => '30%', 'top' => '20px', 'w' => 12, 'h' => 6, 'c' => '#1F8A55', 'r' => -30], ['left' => '62%', 'top' => '40px', 'w' => 10, 'h' => 14, 'c' => '#2F6FA3', 'r' => 35],
        ['left' => '78%', 'top' => '120px', 'w' => 8, 'h' => 8, 'c' => '#B4514A', 'r' => 0], ['left' => '90%', 'top' => '30px', 'w' => 12, 'h' => 6, 'c' => '#D9A441', 'r' => 15],
        ['left' => '46%', 'top' => '8px', 'w' => 8, 'h' => 12, 'c' => '#2F6FA3', 'r' => -15], ['left' => '96%', 'top' => '150px', 'w' => 8, 'h' => 10, 'c' => '#1F8A55', 'r' => 45],
    ];
    $lock = '<svg class="fb-ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8 10.5V8a4 4 0 0 1 8 0v2.5"/></svg>';
@endphp
<div data-state="succeeded" data-attempt-uid="{{ $attemptUid ?? '' }}" role="status" aria-live="polite" style="display:contents">
    <section class="fb-ready" aria-labelledby="fb-ready-title">
        @foreach ($confetti as $piece)
            <span class="fb-confetti" aria-hidden="true" style="left:{{ $piece['left'] }};top:{{ $piece['top'] }};width:{{ $piece['w'] }}px;height:{{ $piece['h'] }}px;background:{{ $piece['c'] }};transform:rotate({{ $piece['r'] }}deg)"></span>
        @endforeach
        <div class="fb-ready-copy">
            <span class="fb-ready-tick" aria-hidden="true"><svg class="fb-ic" viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>
            <h1 id="fb-ready-title" class="fb-ready-title" tabindex="-1" data-testid="generation-success-title">Your website is ready! &#127881;</h1>
            <p class="fb-ready-lede">All {{ $draft['pages'] }} {{ \Illuminate\Support\Str::plural('page', $draft['pages']) }} {{ $draft['pages'] === 1 ? 'is' : 'are' }} written. Take a look, fix anything that isn't quite right, then publish when you're happy.</p>
            <div class="fb-actions">
                <a class="btn btn-primary" href="{{ $draftPreviewUrl }}" data-testid="draft-review-cta" data-draft-home-uid="{{ $draft['home_page_uid'] }}">Review your website <svg class="fb-ic" viewBox="0 0 24 24" aria-hidden="true" style="width:17px;height:17px"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                <a class="btn btn-outline-secondary" href="{{ $studioUrl }}" data-testid="draft-studio-cta">Open Website Studio</a>
            </div>
            <span class="fb-lock">{!! $lock !!}Your live site doesn't change until you publish this draft.</span>
        </div>
        <div class="fb-ready-site">
            @include('customer.business.website.first-build._site', ['draft' => $draft])
        </div>
    </section>

    <div class="fb-stats">
        <div class="fb-stat"><b>{{ number_format($draft['pages']) }}</b><span>{{ \Illuminate\Support\Str::plural('page', $draft['pages']) }} written</span></div>
        <div class="fb-stat"><b>{{ number_format($draft['packages']) }}</b><span>{{ \Illuminate\Support\Str::plural('package', $draft['packages']) }} added</span></div>
        <div class="fb-stat"><b>{{ number_format($draft['photos']) }}</b><span>{{ \Illuminate\Support\Str::plural('photo', $draft['photos']) }} placed</span></div>
        <div class="fb-stat"><b>{{ number_format($draft['words']) }}</b><span>words written</span></div>
    </div>

    <section class="fb-todo" aria-label="Before you publish">
        <b>Before you publish</b>
        <div class="fb-todo-row"><i aria-hidden="true">1</i><span>Check prices and package details are correct</span><a href="{{ $packagesUrl }}">Packages</a></div>
        <div class="fb-todo-row"><i aria-hidden="true">2</i><span>Read your Home page &mdash; this is the first thing visitors see</span><a href="{{ $draftPreviewUrl }}">Open</a></div>
        <div class="fb-todo-row"><i aria-hidden="true">3</i><span>Connect your own domain (optional)</span><a href="{{ $domainsUrl }}">Connect</a></div>
    </section>
</div>
