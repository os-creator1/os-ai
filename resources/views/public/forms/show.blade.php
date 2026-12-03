<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $context->form->name }}</title>
    @include('public.forms._style', ['design' => $version->style()])
    @if (! empty($embed))
        @include('public.forms._embed-style', ['embed' => $embed, 'design' => $version->style()])
    @else
        <style>body{margin:0;background:var(--pf-bg)}</style>
    @endif
</head>
<body class="pf-scope">
<main class="pf-shell">
    @include('public.forms._card', [
        'name' => $context->form->name,
        'preview' => false,
    ])
</main>
@include('public.forms._frame-height')
</body>
</html>
