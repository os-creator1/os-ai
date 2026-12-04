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
    $actBg = $accentVisible ? $accent : $ink;
    $actInk = \App\Library\Forms\Embed\EmbedAppearance::readableOn($actBg);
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
    .pf-shell{container-type:inline-size}
    .pf-done{max-width:620px;margin:0 auto;padding:24px 0;display:flex;flex-direction:column;align-items:stretch;gap:24px;color:var(--pf-text)}
    .pf-done:focus{outline:none}
    .pf-done-head{display:flex;flex-direction:column;align-items:center;gap:14px;text-align:center}
    .pf-done-mark{width:64px;height:64px;border-radius:32px;background:color-mix(in srgb,var(--pf-mark) 16%,transparent);display:flex;align-items:center;justify-content:center}
    .pf-done-title{margin:0;font:400 34px/1.1 'DM Serif Display',Georgia,serif;letter-spacing:-.01em;color:var(--pf-text);overflow-wrap:anywhere}
    .pf-done-text{margin:0;max-width:420px;font-size:15.5px;line-height:1.5;color:var(--pf-muted);overflow-wrap:anywhere}
    .pf-sum{margin:0;border-radius:16px;background:color-mix(in srgb,var(--pf-text) 6%,transparent);border:1px solid color-mix(in srgb,var(--pf-text) 16%,transparent);padding:6px 18px}
    .pf-sum-row{display:flex;align-items:baseline;gap:12px;padding:12px 0;border-top:1px solid color-mix(in srgb,var(--pf-text) 16%,transparent);font-size:15px;color:var(--pf-text);min-width:0}
    .pf-sum-row:first-child{border-top:0}
    .pf-sum-row dt{flex:0 0 min(112px,36%);font-size:12.5px;font-weight:600;text-transform:uppercase;letter-spacing:.06em;color:var(--pf-muted);overflow-wrap:anywhere}
    .pf-sum-row dd{margin:0;min-width:0;overflow-wrap:anywhere;white-space:pre-line}
    .pf-next{display:flex;flex-direction:column;gap:14px}
    .pf-next-h{font-size:12.5px;font-weight:600;text-transform:uppercase;letter-spacing:.08em;color:var(--pf-muted)}
    .pf-step-item{display:flex;gap:14px;align-items:flex-start;min-width:0}
    .pf-step-item b{display:block;font-size:15px;color:var(--pf-text);margin-bottom:2px;overflow-wrap:anywhere}
    .pf-step-d{display:block;font-size:14px;line-height:1.5;color:var(--pf-muted);overflow-wrap:anywhere}
    .pf-num{width:28px;height:28px;border-radius:14px;border:1.5px solid var(--pf-mark);color:var(--pf-mark);font-size:13px;font-weight:700;display:flex;align-items:center;justify-content:center;flex:none}
    .pf-acts{display:flex;gap:10px;border-top:1px solid color-mix(in srgb,var(--pf-text) 16%,transparent);padding-top:22px}
    .pf-act{flex:1 1 0;min-width:0;display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:50px;padding:10px 20px;border-radius:12px;font:700 15px/1.25 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;text-align:center;text-decoration:none;box-sizing:border-box;overflow-wrap:anywhere}
    .pf-act svg{flex:none}
    .pf-act-primary{background:{{ $actBg }};color:{{ $actInk }};border:1px solid transparent}
    .pf-act-primary:hover{filter:brightness(1.08)}
    .pf-act-secondary{background:transparent;color:var(--pf-text);border:1px solid color-mix(in srgb,var(--pf-text) 28%,transparent)}
    .pf-act-secondary:hover{border-color:var(--pf-mark)}
    .pf-act:focus-visible{outline:3px solid var(--pf-focus);outline-offset:3px}
    @if (! $seamless)
    .pf-done{background:#fff;border-radius:24px;padding:40px;box-shadow:0 1px 3px rgba(16,24,40,.08),0 8px 24px rgba(16,24,40,.06)}
    @endif
    @container (max-width:600px){.pf-done{padding-top:16px;padding-bottom:16px}.pf-done-full{gap:20px}.pf-sum-row{flex-direction:column;align-items:stretch;gap:2px}.pf-sum-row dt{flex:none}.pf-acts{flex-direction:column}.pf-act{flex:none;width:100%}@if (! $seamless).pf-done{padding:24px 18px;border-radius:20px}@endif}
</style>
