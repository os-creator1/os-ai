<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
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
        @php
            $extras = $extras ?? ['name' => null, 'rows' => [], 'steps' => [], 'actions' => []];
            $full = $extras['rows'] !== [] || $extras['steps'] !== [] || $extras['actions'] !== [];
            $icons = [
                'sms' => '<path d="M20.5 12a8.5 8.5 0 0 1-12.3 7.6L3.5 20.5l1-4.4A8.5 8.5 0 1 1 20.5 12z"></path>',
                'tel' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"></path>',
                'mailto' => '<rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="M3 7l9 6 9-6"></path>',
            ];
        @endphp
        <section class="pf-done {{ $full ? 'pf-done-full' : '' }}" id="pf-confirmation" tabindex="-1" role="status" aria-labelledby="pf-confirmation-title" data-role="public-form-confirmation">
            <div class="pf-done-head">
                <span class="pf-done-mark"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="var(--pf-mark)" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"></path></svg></span>
                <h2 class="pf-done-title" id="pf-confirmation-title">{{ $full && $extras['name'] ? 'Thanks, '.$extras['name'].'. Request received.' : 'Request received' }}</h2>
                <p class="pf-done-text">{!! nl2br(e($version->success_message)) !!}</p>
            </div>
            @if ($extras['rows'] !== [])
                <dl class="pf-sum" data-role="confirmation-summary">
                    @foreach ($extras['rows'] as $row)
                        <div class="pf-sum-row"><dt>{{ $row['label'] }}</dt><dd>{{ $row['value'] }}</dd></div>
                    @endforeach
                </dl>
            @endif
            @if ($extras['steps'] !== [])
                <div class="pf-next" data-role="confirmation-steps">
                    <span class="pf-next-h">What happens next</span>
                    @foreach ($extras['steps'] as $i => $step)
                        <div class="pf-step-item"><span class="pf-num">{{ $i + 1 }}</span><span>@if ($step['title'] !== '')<b>{{ $step['title'] }}</b>@endif @if ($step['text'] !== '')<span class="pf-step-d">{{ $step['text'] }}</span>@endif</span></div>
                    @endforeach
                </div>
            @endif
            @if ($extras['actions'] !== [])
                <div class="pf-acts" data-role="confirmation-actions">
                    @foreach ($extras['actions'] as $action)
                        @php($scheme = strtolower(strtok($action['url'], ':')))
                        <a class="pf-act pf-act-{{ $action['slot'] }}" href="{{ $action['url'] }}" @if ($scheme === 'https') target="_blank" rel="noopener noreferrer" @endif>@if (isset($icons[$scheme]))<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $icons[$scheme] !!}</svg>@endif{{ $action['label'] }}</a>
                    @endforeach
                </div>
            @endif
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
