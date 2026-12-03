{{-- Seamless / embedded appearance (see App\Library\Forms\Embed\EmbedAppearance). Included AFTER _style, only for a frame
     the owner's snippet marked ?embed=1. $embed is the closed appearance value, $design the version's style tokens.
     The ink tones are chosen independently of the background: a transparent iframe may sit on a dark OR a light page.
     No colour-scheme is declared on the document itself, because a mismatch with the host page's scheme makes the
     browser paint an opaque backdrop behind an otherwise transparent iframe. --}}
@php
    $accent = ($design['accent'] ?? '#2563eb');
    $accent = preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : '#2563eb';
    $seamless = $embed->isSeamless();
    // The ink tones exist for a form that sits directly on the owner's page. The current appearance keeps the form's own
    // white card, where only its native dark-on-light ink is readable, so the tones are ignored there.
    $lightText = $seamless && $embed->text === 'light';
    $darkControls = $seamless && $embed->controls === 'dark';
    $fill = $embed->pageFill();
    $btnInk = \App\Library\Forms\Embed\EmbedAppearance::readableOn($accent);
    $ink = $lightText ? '#f5f1ea' : '#18202b';
    // What the accent has to stand out from. A solid page is known exactly; a transparent one is inferred from the ink
    // the owner chose (light ink means a dark page). The current appearance keeps the form's own card, so nothing to check.
    $seenAgainst = $embed->mode === 'solid' ? $embed->background : ($embed->mode === 'transparent' ? ($lightText ? '#111111' : '#ffffff') : null);
    $accentVisible = $seenAgainst === null || \App\Library\Forms\Embed\EmbedAppearance::contrast($accent, $seenAgainst) >= 3;
    // A button whose colour matches the page would vanish: give it a border in the text colour. The confirmation's check
    // mark falls back to the text colour for the same reason.
    $btnNeedsRim = ! $accentVisible && $embed->mode === 'solid';
    $mark = $accentVisible ? 'var(--pf-accent)' : 'var(--pf-text)';
@endphp
<style>
    html,body{margin:0;background:{{ $fill ?? 'var(--pf-bg)' }}}
    .pf-scope{--pf-text:{{ $ink }};--pf-muted:{{ $lightText ? '#c4bdb3' : '#4a5565' }};--pf-error:{{ $lightText ? '#ff9b91' : '#b42318' }};--pf-focus:{{ $ink }};--pf-mark:{{ $mark }};
        --pf-line:{{ $darkControls ? '#5a6272' : '#8d99a8' }};--pf-ctl-bg:{{ $darkControls ? '#1f2430' : '#ffffff' }};--pf-ctl-ink:{{ $darkControls ? '#f5f1ea' : '#18202b' }}}
    .pf-input,.pf-select,.pf-textarea{background:var(--pf-ctl-bg);color:var(--pf-ctl-ink);@if ($darkControls)color-scheme:dark;@endif}
    .pf-input::placeholder,.pf-textarea::placeholder{color:{{ $darkControls ? '#9aa3b2' : '#6b7685' }}}
    .pf-input:focus,.pf-select:focus,.pf-textarea:focus{outline:3px solid var(--pf-focus);outline-offset:2px;border-color:var(--pf-accent)}
    .pf-btn{color:{{ $btnInk }}@if ($btnNeedsRim);box-shadow:0 0 0 2px var(--pf-text)@endif}
    .pf-btn:focus-visible,.pf-back:focus-visible{outline:3px solid var(--pf-focus);outline-offset:3px}
    .pf-back{color:var(--pf-muted)}
    .pf-error{background:{{ $lightText ? 'rgba(255,155,145,.14)' : '#fef3f2' }};border-color:var(--pf-error)}
    @if ($seamless)
    .pf-shell{max-width:none;padding:0}
    .pf-card{background:transparent;border:0;border-radius:0;box-shadow:none;padding:0}
    @endif

    /* Confirmation (public.forms.thanks), shared with the form's embedded layout */
    .pf-done{max-width:620px;margin:0 auto;padding:24px 0;display:flex;flex-direction:column;align-items:center;gap:14px;text-align:center;color:var(--pf-text)}
    .pf-done:focus{outline:none}
    .pf-done-mark{width:64px;height:64px;border-radius:32px;background:color-mix(in srgb,var(--pf-mark) 16%,transparent);display:flex;align-items:center;justify-content:center}
    .pf-done-title{margin:0;font:400 34px/1.1 'DM Serif Display',Georgia,serif;letter-spacing:-.01em;color:var(--pf-text)}
    .pf-done-text{margin:0;max-width:420px;font-size:15.5px;line-height:1.5;color:var(--pf-muted)}
    @if (! $seamless)
    .pf-done{background:#fff;border-radius:24px;padding:40px;box-shadow:0 1px 3px rgba(16,24,40,.08),0 8px 24px rgba(16,24,40,.06);gap:14px}
    @endif
    @media (max-width:640px){.pf-done{padding-top:16px;padding-bottom:16px}@if (! $seamless).pf-done{padding:24px 18px;border-radius:20px}@endif .pf-done-title{font-size:30px}}
</style>
