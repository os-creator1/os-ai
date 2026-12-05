@php $plannedCount = count($plannedPages); @endphp
<div class="fb-head" data-state="running" role="status" aria-live="polite">
    <div class="fb-head-text">
        <div class="fb-eyebrow-row"><span class="fb-loader" aria-hidden="true"><i></i><i></i><i></i></span><span class="fb-eyebrow">Building your website</span></div>
        <h1 class="fb-title" tabindex="-1" data-testid="generation-running-text">Your new site is taking shape &#10024;</h1>
        <p class="fb-lede">
            @if ($plannedCount > 0)We're writing {{ $plannedCount }} {{ \Illuminate\Support\Str::plural('page', $plannedCount) }} from your answers.@else We're writing your pages from your answers.@endif
            It keeps going if you leave.
        </p>
    </div>
    <div class="fb-meter">
        @if ($plannedCount > 0)
            <div class="fb-meter-count"><b>{{ $plannedCount }}</b><span>{{ \Illuminate\Support\Str::plural('page', $plannedCount) }} planned</span></div>
        @else
            <div class="fb-meter-count"><span>Writing your pages&hellip;</span></div>
        @endif
        {{-- Indeterminate on purpose: the build only reports "running", so no percentage or completed step is shown. --}}
        <div class="fb-track" aria-hidden="true"><span></span></div>
    </div>
</div>
<div class="fb-row">
    @if ($plannedCount > 0)
        <section class="fb-pages" aria-label="Pages in this build">
            <b>Pages</b>
            @foreach ($plannedPages as $title)
                <div class="fb-page"><i aria-hidden="true"></i><span>{{ $title }}</span></div>
            @endforeach
        </section>
    @endif
    <div class="fb-stage">
        @include('customer.business.website.first-build._site', ['draft' => null])
        <div class="fb-notes">
            <div class="fb-note"><svg class="fb-ic" viewBox="0 0 24 24" aria-hidden="true" style="color:var(--wb-brand-ink)"><path d="M14 5H7a1 1 0 0 0-1 1v12a1 1 0 0 0 1 1h7M11 12h9M17 9l3 3-3 3"/></svg><span><b>Safe to leave.</b> It keeps building. Open Website again and you'll land right back here.</span></div>
            <div class="fb-note"><svg class="fb-ic" viewBox="0 0 24 24" aria-hidden="true" style="color:var(--wb-ok-ink)"><rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8 10.5V8a4 4 0 0 1 8 0v2.5"/></svg><span><b>Nothing goes live yet.</b> You publish only when you choose to.</span></div>
        </div>
        <a href="{{ route('user.home') }}" class="btn btn-outline-secondary" style="align-self:flex-start">Go to Home while you wait</a>
    </div>
</div>
