<figure class="st{{ $big ? ' st-big' : '' }}" style="margin:0">
    <div class="st-vid{{ $s['short'] ? ' st-short' : '' }}" data-story="{{ $s['embedUrl'] }}" data-title="Customer story: {{ $s['customerName'] }}">
        <img src="{{ $s['thumb'] }}" alt="" loading="lazy" width="480" height="360">
        <button type="button" class="st-play" data-story-play aria-label="Play video: {{ $s['customerName'] }}"><svg viewBox="0 0 24 24" aria-hidden="true" width="26" height="26" fill="currentColor"><path d="M7 4.5v15l13-7.5z"/></svg></button>
        <a class="st-fallback" href="{{ $s['watchUrl'] }}" rel="noopener" target="_blank">Watch on YouTube</a>
    </div>
    <figcaption>
        <b>{{ $s['customerName'] }}</b>@if ($s['businessName']) · {{ $s['businessName'] }}@endif
        @if ($s['quote'])<br><span>“{{ $s['quote'] }}”</span>@endif
    </figcaption>
</figure>
