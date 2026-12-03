{{--
    Customer stories: the SAME approved list as the main website (MarketingSite::testimonials(), config marketing.testimonials), in the
    same order, so testimonial 1 is first. This is the design's "All N owner videos" section (#videos), rendered once below both layouts.
    The phone layout's hero card (_testimonial-hero) shows testimonial 1 and links here. Receives: $testimonials and $testimonialCopy (the main site's origin disclaimers).
--}}
@php($stories = array_values(array_filter($testimonials['all'], fn ($s) => ! $s['placeholder'])))
@if (count($stories) > 0)
<section class="wrap" id="videos" aria-labelledby="h2v" style="padding-top:40px;padding-bottom:24px;display:flex;flex-direction:column;gap:18px">
    <span class="eyebrow">Testimonials</span>
    <h2 id="h2v" class="mh">All {{ count($stories) }} owner videos</h2>
    <div class="st-grid">
        @foreach ($stories as $s)
            @include('photobooth-landing._story', ['s' => $s, 'big' => false])
        @endforeach
    </div>
    @if ($testimonials['hasJazmin'])
    <p style="margin:0;font-size:13px;color:#6B625E;line-height:1.5">{{ $testimonialCopy['jazmin'] }}</p>
    @endif
    @if ($testimonials['hasUnspecified'])
    <p style="margin:0;font-size:13px;color:#6B625E;line-height:1.5">{{ $testimonialCopy['unspecified'] }}</p>
    @endif
</section>
<script>
(function () {
    [].forEach.call(document.querySelectorAll('.lp [data-story]'), function (box) {
        var btn = box.querySelector('[data-story-play]');
        if (!btn) { return; }
        btn.addEventListener('click', function () {
            var f = document.createElement('iframe');
            f.src = box.getAttribute('data-story');
            f.title = box.getAttribute('data-title') || 'Customer story';
            f.allow = 'autoplay; encrypted-media; picture-in-picture';
            f.allowFullscreen = true;
            f.referrerPolicy = 'strict-origin-when-cross-origin';
            box.innerHTML = '';
            box.appendChild(f);
        });
    });
})();
</script>
@endif
