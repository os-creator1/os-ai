{{--
    Customer stories: the SAME approved list as the main website (MarketingSite::testimonials(), config marketing.testimonials),
    in the same order. The featured story (testimonial 1) is the large one at the top. Click-to-load: a thumbnail and a real
    button until the visitor clicks, then a youtube-nocookie iframe; "Watch on YouTube" works without JavaScript.
    Rendered once, below both layouts. Receives: $testimonials (MarketingSite::testimonials()).
--}}
@php
    $featured = $testimonials['featured'];
    $others = array_values(array_filter($testimonials['all'], fn ($s) => ! $s['placeholder'] && ($featured === null || $s['id'] !== $featured['id'])));
@endphp
@if ($featured !== null && ! $featured['placeholder'])
<section class="wrap" id="stories" aria-labelledby="stories-h" style="padding-top:56px;padding-bottom:24px">
    <h2 id="stories-h" style="margin:0 0 20px;font-size:30px;font-weight:800;letter-spacing:-.02em">What our customers say</h2>
    <div class="st-feature">
        @include('photobooth-landing._story', ['s' => $featured, 'big' => true])
    </div>
    @if (count($others) > 0)
    <div class="st-grid">
        @foreach ($others as $s)
            @include('photobooth-landing._story', ['s' => $s, 'big' => false])
        @endforeach
    </div>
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
