{{-- The phone design's "From booth owners" card under the hero button: testimonial 1 (the featured / first story) and a link to all of them. Receives: $testimonials. --}}
@php($first = $testimonials['featured'] ?? ($testimonials['all'][0] ?? null))
@if ($first !== null && ! $first['placeholder'])
<div style="display:flex;flex-direction:column;gap:12px;margin-top:6px" aria-labelledby="h2t"><span id="h2t" class="eyebrow">From booth owners</span>
    @include('photobooth-landing._story', ['s' => $first, 'big' => true])
    @if ($first['context'] === 'jazmin_media')
    <p style="margin:0;font-size:13px;color:#6B625E;line-height:1.5">{{ $testimonialCopy['jazmin'] }}</p>
    @elseif ($first['context'] === 'unspecified')
    <p style="margin:0;font-size:13px;color:#6B625E;line-height:1.5">{{ $testimonialCopy['unspecified'] }}</p>
    @endif
    <a href="#videos" class="cta2" style="min-height:50px;font-size:16px"><span>See More Testimonials</span><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M12 5v14M6 13l6 6 6-6"></path></svg></a>
</div>
@endif
