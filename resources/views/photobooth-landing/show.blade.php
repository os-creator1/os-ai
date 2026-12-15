{{--
    The outreach landing page of a niche domain (1440px desktop and 390px mobile designs; the wording is `$n`, see App\Library\Marketing\Niche). The two layouts are two markup sets
    in the design, shown by width (.d-only / .m-only in free-tools.css); ids in the mobile set carry an "-m" suffix.
    Receives: $hero, $calendar (the agency calendar embed, or null), $cta (booking links per button), $tools (Free Tools links), $mainSite, $analytics, $canonical.
--}}
@include('free-tools._head', [
    'title' => $n['seo.landing_title'],
    'description' => $n['seo.landing_description'],
    'canonical' => $canonical,
    'noindex' => true,
])
<body>
<div class="lp">
    <div class="d-only">
@include('photobooth-landing._desktop')
    </div>
    <div class="m-only">
@include('photobooth-landing._mobile')
    </div>
@if (! empty($testimonials))
@include('photobooth-landing._testimonials', ['testimonials' => $testimonials, 'testimonialCopy' => $testimonialCopy])
@endif
@if (! empty($calendar))
@include('photobooth-landing._calendar', ['calendar' => $calendar])
@endif
@include('photobooth-landing._footer')
</div>
@include('public.analytics._script', ['analytics' => $analytics ?? null])
</body>
</html>
