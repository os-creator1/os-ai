{{--
    The free website preview page (V2 design; one responsive layout for the 1440px and 390px boards). No prices anywhere.
    Receives: $tags (incoming campaign tags), $events, $testimonials (the main site's approved stories), $testimonialCopy, $tools, $endpoints,
    $calendarAvailable, $mainSite, $analytics, $canonical.
--}}
@php
    $arrow = '<svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="#2A0F0D" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
    $cal = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="#FFFFFF" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><rect x="3.500" y="5" width="17" height="15.500" rx="2.500"/><path d="M3.500 10h17M8 3v4M16 3v4"/></svg>';
    $bar = '<div class="bbar"><i style="background:#E3A39C"></i><i style="background:#E8CF9A"></i><i style="background:#A9CFB2"></i><span style="flex:1;margin-left:12px;height:22px;border-radius:11px;background:#FFFFFF;font-size:12.5px;color:#8A817C;display:flex;align-items:center;padding:0 12px">yourphotobooth.com</span></div>';
    $nav = '<span style="position:absolute;top:16px;left:20px;right:20px;display:flex;align-items:center;gap:16px;font-size:13.5px;font-weight:600;color:rgba(255,255,255,.9);text-shadow:0 1px 6px rgba(0,0,0,.4)"><b style="color:#FFFFFF;font-size:16px;flex:1">Your Booth Co.</b>Packages<span>Gallery</span><span>Reviews</span></span>';
    $headline = '<div style="padding:18px 22px;display:flex;align-items:center;gap:14px;flex-wrap:wrap"><b style="flex:1 1 220px;font-family:\'Playfair Display\',Georgia,serif;font-size:24px;line-height:1.15">Photo booths for weddings &amp; events</b><span style="display:inline-flex;align-items:center;gap:8px;background:#B4514A;color:#FFFFFF;border-radius:12px;padding:0 16px;height:48px;font-size:15.5px;font-weight:800;white-space:nowrap">'.$cal.'Check your date</span></div>';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Free photo booth website preview — MotionGrove</title>
    <meta name="description" content="A free website preview for photo booth owners, built around your event photos and packages, with a form where customers can check their date.">
    <link rel="canonical" href="{{ $canonical }}">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" href="{{ asset('marketing/img/mg-mark.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700;800;900&amp;family=Playfair+Display:ital,wght@0,700;0,800;1,700&amp;display=swap">
    <link rel="stylesheet" href="{{ asset('marketing/css/free-website.css') }}?v={{ filemtime(public_path('marketing/css/free-website.css')) }}">
@if (! empty($pixelId))
    <script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','{{ $pixelId }}');fbq('track','PageView');</script>
@endif
    <style>body{margin:0;background:#F7F5F2}html{scroll-behavior:smooth;scroll-padding-top:12px}</style>
</head>
<body>
<div class="lp v2">
<header class="dark" style="border-bottom:1px solid rgba(255,255,255,.08)"><div class="wrap" style="display:flex;align-items:center;gap:16px;min-height:68px"><span style="flex:1">@include('free-website._logo', ['dark' => true])</span><a class="gbtn hide-m" href="#request" data-cta="nav" style="min-height:44px;font-size:15px;padding:0 18px;box-shadow:none">Get my free website preview</a></div></header>
<main>
<section class="dark"><div class="wrap hero2">
<div style="display:flex;flex-direction:column;gap:20px;min-width:0">
<span class="aud">FOR PHOTO BOOTH OWNERS</span>
<h1 style="font-family:'Playfair Display',Georgia,serif;font-size:64px;line-height:1.02;letter-spacing:-.02em;font-weight:800">Your photo booth website. <span style="color:#E2B868;font-style:italic">On us.</span></h1>
<p style="font-size:19px;line-height:1.55;color:rgba(247,239,227,.9)">We'll build your site with your event photos, packages, and a form where customers can check their date. The build is free, and your first 12 months of hosting are included.</p>
<div style="display:flex;flex-direction:column;gap:12px;align-items:flex-start"><a class="gbtn" href="#request" data-cta="hero">Get my free website preview{!! $arrow !!}</a>
<span style="font-size:15px;color:rgba(247,239,227,.75)">Send Matt your details, then pick a time to see your preview with him.</span></div>
</div>
<div style="min-width:0"><div style="position:relative"><span class="exlab">Example website</span><div class="browser">
{!! $bar !!}
<div style="position:relative;height:320px;overflow:hidden"><img src="{{ asset('marketing/img/free-website/example-hero.jpg') }}" alt="Guests having fun at a photo booth" width="1600" height="1039" style="width:100%;height:100%;object-fit:cover;object-position:center 28%;display:block">{!! $nav !!}</div>
{!! $headline !!}</div></div></div>
</div></section>

@if (! empty($testimonials) && ! empty($testimonials['featured']) && ! $testimonials['featured']['placeholder'])
<section class="wrap" data-step-section="story" style="max-width:704px;padding-top:56px;padding-bottom:0">
@include('photobooth-landing._testimonial-hero', ['testimonials' => $testimonials, 'testimonialCopy' => $testimonialCopy])
</section>
@endif

<section class="sec" data-step-section="get" style="padding-top:72px;padding-bottom:56px" aria-labelledby="ex2"><div class="wrap" style="display:flex;flex-direction:column;gap:32px;align-items:center">
<div style="text-align:center;display:flex;flex-direction:column;gap:10px;max-width:720px"><span class="eyebrow">What you get</span><h2 id="ex2">Show your packages and let customers check their date.</h2><p class="lead" style="font-size:18px">Clear package choices and a date-check form, so customers can ask without hunting through Instagram.</p></div>
<div style="width:100%;max-width:820px"><div style="position:relative"><span class="exlab">Example website</span><div class="browser">
{!! $bar !!}
<div class="crop-m" style="position:relative;height:360px;overflow:hidden"><img src="{{ asset('marketing/img/free-website/example-packages.jpg') }}" alt="Guests having fun at a photo booth" width="1600" height="1066" loading="lazy" style="width:100%;height:100%;object-fit:cover;object-position:center 25%;display:block">{!! $nav !!}</div>
<div class="crop-m">{!! $headline !!}</div>
<div style="padding:18px 22px 22px;display:flex;flex-direction:column;gap:12px"><span style="font-size:12px;font-weight:800;letter-spacing:.08em;color:#8A817C">PACKAGES</span>
<div style="display:flex;gap:10px">
@foreach ([['Classic', '2 hrs · prints'], ['Glam', '3 hrs · backdrop'], ['Corporate', 'Branded prints']] as [$pn, $pd])
<div style="flex:1;border:1px solid #EFE8E1;border-radius:12px;padding:12px;display:flex;flex-direction:column;gap:4px"><b style="font-size:14px">{{ $pn }}</b><span style="font-size:12.5px;color:#6B625E">{{ $pd }}</span></div>
@endforeach
</div>
<div class="ex2form" style="border-radius:14px;background:#F7F5F2;padding:14px;display:grid;grid-template-columns:1fr 1fr auto;gap:10px;align-items:end"><div class="field"><span>Event date</span>Sat, Jun 14</div><div class="field"><span>Venue</span>The Grand Hall</div><span style="background:#B4514A;color:#FFFFFF;border-radius:10px;padding:11px 14px;font-size:14px;font-weight:800;white-space:nowrap">Check your date</span></div></div>
</div></div></div></div></section>

<section class="sec" style="background:#FFFFFF;border-top:1px solid #EAE4DE;border-bottom:1px solid #EAE4DE;padding-top:64px;padding-bottom:64px" aria-labelledby="how"><div class="wrap" style="display:flex;flex-direction:column;gap:26px">
<h2 id="how" style="text-align:center">How it works</h2><div class="steps3">
<div class="st3"><span class="n">1</span><b>Tell us about your booth business.</b></div>
<div class="st3"><span class="n">2</span><b>We build a preview around your photos, packages, and the events you want.</b></div>
<div class="st3"><span class="n">3</span><b>See it with Matt or by email, then decide whether you want to use it.</b></div>
</div></div></section>


<section class="sec" style="padding-top:64px;padding-bottom:40px" aria-label="Request form"><div class="wrap">
<div class="fcard" id="request" data-step-section="form" tabindex="-1"
     data-save="{{ $endpoints['save'] }}" data-thanks="{{ $thanks ? '1' : '0' }}" data-thanks-url="{{ $thanksUrl }}" data-form-url="{{ $formUrl }}" data-pixel="{{ empty($pixelId) ? '0' : '1' }}" data-tags="{{ json_encode((object) $tags) }}" data-calendar="{{ $calendarAvailable ? '1' : '0' }}">

<form data-view="form" method="post" action="{{ $endpoints['save'] }}" novalidate style="display:flex;flex-direction:column;gap:18px">
<div style="display:flex;flex-direction:column;gap:6px"><span class="eyebrow">Free website preview</span><h2 style="font-size:32px">Tell us about your booth business</h2><p style="font-size:15.5px;color:#6B625E">Takes about a minute. Next you&rsquo;ll pick a time to see your website with Matt.</p></div>
<div class="hp" aria-hidden="true"><label>Leave this empty <input type="text" name="review_hp" tabindex="-1" autocomplete="off"></label></div>
<label class="fl2" for="fw-name"><span class="l">Your name</span><input class="in2" id="fw-name" name="contact_name" type="text" placeholder="First and last name" autocomplete="name" autocapitalize="words" enterkeyhint="next" maxlength="120" required></label>
<label class="fl2" for="fw-email"><span class="l">Email address</span><input class="in2" id="fw-email" name="email" type="email" placeholder="you@yourbooth.com" autocomplete="email" inputmode="email" autocapitalize="none" autocorrect="off" spellcheck="false" enterkeyhint="next" maxlength="190" required></label>
<label class="fl2" for="fw-phone"><span class="l">Phone number</span><input class="in2" id="fw-phone" name="phone" type="tel" inputmode="tel" placeholder="(555) 123-4567" autocomplete="tel" enterkeyhint="next" maxlength="30" required></label>
<label class="fl2" for="fw-biz"><span class="l">Business name <span class="o">(optional)</span></span><input class="in2" id="fw-biz" name="name" type="text" placeholder="e.g. Northside Photo Booth" autocomplete="organization" autocapitalize="words" enterkeyhint="done" maxlength="120"></label>
<p role="alert" data-error style="color:#A3352A;font-weight:700;font-size:15px;margin:0" hidden></p>
<button type="submit" class="rbtn" style="width:100%">Request my free preview<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="#FFFFFF" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
</form>

<div data-view="choose" hidden style="display:flex;flex-direction:column;gap:18px">
<span style="align-self:flex-start;display:inline-flex;align-items:center;gap:8px;background:#E4F0EA;color:#1F5E4A;border-radius:999px;padding:6px 12px;font-size:13.5px;font-weight:800"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="#1F5E4A" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg><span>Request saved for <span data-biz></span></span></span>
<h2 style="font-size:32px">How would you like to see your website?</h2>
<p style="font-size:16.5px;line-height:1.55;color:#4A4340">Pick a time and Matt will walk you through your preview. You can tell him what you'd change and ask questions as you go.</p>
<p role="alert" data-choice-error style="color:#A3352A;font-weight:700;font-size:15px;margin:0" hidden></p>
@if (! empty($calendar))<button type="button" class="rbtn" data-calendar-open style="width:100%">{!! $cal !!}Pick a time to see my website</button>
@elseif ($calendarAvailable)<a class="rbtn" data-calendar-link href="#" style="width:100%">{!! $cal !!}Pick a time to see my website</a>@endif
<button type="button" class="obtn" data-email style="width:100%"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="#181413" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><rect x="3" y="5.500" width="18" height="13" rx="2.500"/><path d="M4 7l8 6 8-6"/></svg>Email me the preview instead</button>
<button type="button" data-back style="align-self:center;border:0;background:transparent;font-family:inherit;font-size:14px;font-weight:600;color:#6B625E;cursor:pointer;min-height:40px;text-decoration:underline">Edit my details</button>
</div>

<div data-view="emailed" hidden style="display:flex;flex-direction:column;gap:18px">
<span style="width:60px;height:60px;border-radius:30px;background:#E4F0EA;display:flex;align-items:center;justify-content:center"><svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="#1F5E4A" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><rect x="3" y="5.500" width="18" height="13" rx="2.500"/><path d="M4 7l8 6 8-6"/></svg></span>
<h2 style="font-size:30px">Done. Your preview will come by email.</h2>
<p style="font-size:16.5px;line-height:1.55;color:#4A4340">Matt will build a preview for <b data-biz></b> and send it to <b data-mail></b>. If he needs photos or package details, he'll ask in that email. There is no set delivery time, because a person prepares it.</p>
@if (! empty($calendar))<button type="button" data-calendar-open style="align-self:flex-start;border:0;background:transparent;padding:0;font-family:inherit;cursor:pointer;font-size:15px;font-weight:700;color:#8F3B35;text-decoration:underline">Changed your mind? Pick a time instead</button>
@elseif ($calendarAvailable)<a data-calendar-link href="#" style="font-size:15px;font-weight:700">Changed your mind? Pick a time instead</a>@endif
</div>
</div></div></section>

@if (! empty($calendar))
{{-- The photo booth landing page's own booking section (#book), copied as is; it opens after the request is saved. --}}
@include('photobooth-landing._calendar', ['calendar' => $calendar, 'hidden' => true])
@endif

<section class="wrap" style="padding-bottom:64px" aria-labelledby="faq"><div class="faq"><h3 id="faq" style="font-size:21px">What's the catch?</h3><p style="font-size:16.5px;line-height:1.6;color:#4A4340">We also offer optional help with local SEO and inquiry follow-up. You can use the free website without buying either. Hosting is included for the first year, and renewing after that is your choice.</p></div>
<div style="display:flex;justify-content:center;margin-top:28px"><a class="gbtn" href="#request" data-cta="final">Get my free website preview{!! $arrow !!}</a></div></section>

<section class="wrap" style="max-width:760px;padding-bottom:56px" aria-label="Free tools">
<div class="ft" id="free-tools" data-step-section="tools"><div style="display:flex;align-items:center;gap:10px"><span style="background:#181413;color:#F3C76B;border-radius:10px;padding:6px 10px;font-size:13px;font-weight:800;letter-spacing:.06em">FREE TOOLS</span><span style="font-size:14px;font-weight:700;color:#7A4A05">No call needed</span></div>
<b class="mh" style="font-size:24px">See what's costing you bookings.</b>
<a class="t" data-step-click="tool_check" href="{{ $tools['booking-check'] }}"><span style="width:42px;height:42px;border-radius:12px;background:#F6E7E4;display:flex;align-items:center;justify-content:center;flex:none"><svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="#8F3B35" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><circle cx="12" cy="12" r="8.5"></circle><path d="M15.5 8.5l-2 5-5 2 2-5z"></path></svg></span><span style="flex:1"><b>Booking check</b><span class="k" style="color:#1F5E4A">Instant · 2 minutes</span></span><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="#8F3B35" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M5 12h14M13 6l6 6-6 6"></path></svg></a>
<a class="t" data-step-click="tool_local" href="{{ $tools['local-search-review'] }}"><span style="width:42px;height:42px;border-radius:12px;background:#E4EEF6;display:flex;align-items:center;justify-content:center;flex:none"><svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="#1F5682" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><circle cx="11" cy="11" r="7"></circle><path d="M20 20l-3.5-3.5"></path></svg></span><span style="flex:1"><b>Local search review</b><span class="k" style="color:#1F5682">Done by Matt</span></span><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="#8F3B35" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M5 12h14M13 6l6 6-6 6"></path></svg></a>
<a class="t" data-step-click="tool_ads" href="{{ $tools['google-ads-review'] }}"><span style="width:42px;height:42px;border-radius:12px;background:#E4EEF6;display:flex;align-items:center;justify-content:center;flex:none"><svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="#1F5682" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M4 15V9l12-5v16L4 15z"></path><path d="M8 15.5V20"></path></svg></span><span style="flex:1"><b>Google Ads review</b><span class="k" style="color:#1F5682">If you run ads · done by Matt</span></span><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="#8F3B35" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M5 12h14M13 6l6 6-6 6"></path></svg></a></div>
</section>
@if (! empty($testimonials))
<div data-step-section="videos">@include('photobooth-landing._testimonials', ['testimonials' => $testimonials, 'testimonialCopy' => $testimonialCopy])</div>
@endif

</main>
<footer class="wrap foot"><span style="display:flex;align-items:center;gap:14px">@include('free-website._logo', ['dark' => false])<span>© {{ now()->year }} MotionGrove</span></span><span><a href="{{ $mainSite }}/privacy-policy">Privacy</a><a href="{{ $mainSite }}/terms-of-service">Terms</a></span></footer>
</div>
@unless ($thanks ?? false)<script src="{{ asset('marketing/js/page-steps.js') }}?v={{ filemtime(public_path('marketing/js/page-steps.js')) }}" defer></script>@endunless
<script src="{{ asset('marketing/js/free-website.js') }}?v={{ filemtime(public_path('marketing/js/free-website.js')) }}" defer></script>
@include('public.analytics._script', ['analytics' => $analytics ?? null])
</body>
</html>
