<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $context->form->name }}</title>
    {{-- The style of the version the visitor completed, like their thank-you message. --}}
    @include('public.forms._style', ['design' => $version->style()])
    @if (! empty($embed))
        @include('public.forms._embed-style', ['embed' => $embed, 'design' => $version->style()])
    @else
        <style>body{margin:0;background:var(--pf-bg)}</style>
    @endif
</head>
<body class="pf-scope">
<main class="pf-shell" data-role="public-form-thanks">
    @if (! empty($embed))
        {{-- Embedded confirmation (design: "Form submitted" exports). Reached only by the server's redirect after it ACCEPTED the
             submission, so it is never shown for a refused one. Keyboard focus moves here so the change is announced. --}}
        <section class="pf-done" id="pf-confirmation" tabindex="-1" role="status" aria-labelledby="pf-confirmation-title" data-role="public-form-confirmation">
            <span class="pf-done-mark"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="var(--pf-mark)" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"></path></svg></span>
            <h2 class="pf-done-title" id="pf-confirmation-title">Request received</h2>
            <p class="pf-done-text">{!! nl2br(e($version->success_message)) !!}</p>
        </section>
        <script>(function () { var el = document.getElementById('pf-confirmation'); if (el) { el.focus({preventScroll: true}); } }());</script>
    @else
    <div class="pf-card">
        <h1 class="pf-title">{{ $context->form->name }}</h1>
        {{-- The thank-you of the version the visitor completed (see PublicFormController::thanks). --}}
        <p>{{ $version->success_message }}</p>
    </div>
    @endif
</main>
@include('public.forms._frame-height')
@if (! empty($announce))
    {{-- Where it may be announced: this app's own origin plus the exact origins allowed to frame the form (never a wildcard). --}}
    @php($announceOrigins = array_values(array_unique(array_merge([request()->getSchemeAndHttpHost()], (array) request()->attributes->get('form_frame_origins', [])))))
    {{-- A stored submission, announced once to each allowed embedding origin (a message to any other origin is dropped by the
         browser). The payload is two random ids: no contact details, answers or consent. The parent decides what to do. --}}
    <script>
        (function () {
            if (window.parent === window) { return; }
            var message = {type: 'motiongrove:lead_submitted', version: 1, deployment_uid: @json($announce['deployment_uid']), submission_uid: @json($announce['submission_uid'])};
            @json($announceOrigins).forEach(function (origin) { window.parent.postMessage(message, origin); });
        }());
    </script>
@endif
</body>
</html>
