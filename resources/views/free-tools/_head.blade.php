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
    <link rel="icon" href="{{ asset('marketing/img/mg-mark.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700;800&amp;display=swap">
    <link rel="stylesheet" href="{{ asset('marketing/css/free-tools.css') }}?v={{ is_file(public_path('marketing/css/free-tools.css')) ? filemtime(public_path('marketing/css/free-tools.css')) : 1 }}">
    <style>body{margin:0;background:#F7F5F2}</style>
</head>
