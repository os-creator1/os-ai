<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ $canonical }}">
@if (! empty($noindex))
    <meta name="robots" content="noindex, nofollow">
@endif
@if (! empty($n) && $n['id.og'])
{{-- Open Graph / Twitter card: only for niches that opt in (id.og), so the original photo booth pages' head is unchanged. --}}
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="MotionGrove">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:image" content="{{ app(\App\Library\Marketing\MarketingSite::class)->asset((string) config('marketing.site.og_image')) }}">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="{{ $title }}">
    <meta name="twitter:description" content="{{ $description }}">
@endif
    <link rel="icon" href="{{ asset('marketing/img/mg-mark.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700;800&amp;display=swap">
    <link rel="stylesheet" href="{{ asset('marketing/css/free-tools.css') }}?v={{ is_file(public_path('marketing/css/free-tools.css')) ? filemtime(public_path('marketing/css/free-tools.css')) : 1 }}">
    <style>body{margin:0;background:#F7F5F2}</style>
</head>
