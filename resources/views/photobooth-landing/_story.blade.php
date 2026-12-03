{{-- One testimonial: the design's video card. Click-to-load (thumbnail + button, then a youtube-nocookie iframe); "Watch on YouTube" works without JavaScript. $big = the larger play button in the hero card. --}}
<div class="st{{ $big ? ' st-big' : '' }}" style="display:flex;flex-direction:column;gap:8px">
    <div class="st-vid{{ $s['short'] ? ' st-short' : '' }}" data-story="{{ $s['embedUrl'] }}" data-title="Customer story: {{ $s['customerName'] }}">
        <img src="{{ $s['thumb'] }}" alt="" loading="lazy" width="480" height="360">
        <button type="button" class="st-play" data-story-play aria-label="Play testimonial video {{ $s['order'] }}"><svg viewBox="0 0 24 24" aria-hidden="true" width="26" height="26"><path d="M8 5.5v13l10-6.5z" fill="#B4514A"/></svg></button>
        <span class="st-label"><span>Testimonial video {{ $s['order'] }}</span><a href="{{ $s['watchUrl'] }}" rel="noopener" target="_blank">Watch on YouTube</a></span>
    </div>
    <span style="font-size:14.5px;font-weight:700;color:#181413">{{ $s['customerName'] }}@if ($s['businessName']) · <span style="font-weight:500;color:#6B625E">{{ $s['businessName'] }}@if ($s['location']), {{ $s['location'] }}@endif</span>@endif</span>
    @include('marketing.partials.testimonial-meta', ['s' => $s])
    @if ($s['quote'])<span style="font-size:14.5px;color:#4A4340">“{{ $s['quote'] }}”</span>@endif
</div>
