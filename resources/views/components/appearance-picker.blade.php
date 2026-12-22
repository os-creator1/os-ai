{{--
    The appearance choices: Light, Dark and Mocha as miniature previews, plus
    "match my device". One component for the top bar popover and the Settings
    hub. `inputs` renders real radio inputs (the Settings form control); the
    default renders role="radio" buttons for the popover. Saving and applying is
    window.MGAppearance.choose() (panels/appearance-boot). The previews use each
    theme's own fixed colours, so a theme can be seen before it is picked.
--}}
@props(['inputs' => false, 'labelledby' => null, 'label' => 'Appearance'])

@php
    $current = \App\Library\Appearance\Appearance::forUser(Auth::user());
    $themes = ['light' => ['Light', 'sun'], 'dark' => ['Dark', 'moon'], 'mocha' => ['Mocha', 'coffee'], 'system' => ['System', 'monitor']];
@endphp

<div {{ $attributes->class(['mg-theme-picker']) }} role="radiogroup" data-mg-picker
     @if($labelledby) aria-labelledby="{{ $labelledby }}" @else aria-label="{{ $label }}" @endif>
    @foreach ($themes as $value => [$text, $icon])
        @php $tag = $inputs ? 'label' : 'button'; @endphp
        <{{ $tag }} class="mg-theme-card mg-theme-card--{{ $value }}"
            @unless($inputs) type="button" role="radio" data-mg-value="{{ $value }}" aria-checked="{{ $current === $value ? 'true' : 'false' }}" tabindex="{{ $current === $value ? '0' : '-1' }}" @endunless>
            @if($inputs)
                <input type="radio" name="appearance" value="{{ $value }}" @checked($current === $value)>
            @endif
            @if($value !== 'system')
                <span class="mg-theme-mini mg-theme-mini--{{ $value }}" aria-hidden="true">
                    <i class="mg-theme-mini__side"></i><i class="mg-theme-mini__bar"></i>
                    <i class="mg-theme-mini__card"></i><i class="mg-theme-mini__card"></i><i class="mg-theme-mini__chart"></i>
                </span>
            @endif
            <span class="mg-theme-name"><x-ds-icon :name="$icon" size="15" aria-hidden="true" />{{ $value === 'system' ? 'Match my device' : $text }}<x-ds-icon name="check" size="15" class="mg-theme-check" aria-hidden="true" /></span>
        </{{ $tag }}>
    @endforeach
</div>

@once
<style>
    .mg-theme-picker{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.6rem}
    .mg-theme-card{position:relative;display:flex;flex-direction:column;gap:.45rem;margin:0;padding:.4rem;border:1px solid var(--color-border);border-radius:.75rem;background:var(--color-surface);color:var(--color-text-primary);font:inherit;cursor:pointer;text-align:left}
    .mg-theme-card:hover{border-color:var(--color-border-strong)}
    .mg-theme-card input{position:absolute;inset:0;width:100%;height:100%;margin:0;opacity:0;cursor:pointer}
    .mg-theme-card[aria-checked="true"],.mg-theme-card:has(input:checked){border-color:var(--color-primary);box-shadow:0 0 0 3px var(--color-primary-soft-bg)}
    .mg-theme-card:focus-visible,.mg-theme-card:has(input:focus-visible){outline:2px solid var(--color-focus-ring);outline-offset:2px}
    .mg-theme-name{display:flex;align-items:center;gap:.35rem;font-size:.85rem;font-weight:600;line-height:1.2}
    .mg-theme-check{margin-left:auto;visibility:hidden;color:var(--color-link)}
    .mg-theme-card[aria-checked="true"] .mg-theme-check,.mg-theme-card:has(input:checked) .mg-theme-check{visibility:visible}
    .mg-theme-card--system{grid-column:1/-1;flex-direction:row;align-items:center;padding:.5rem .6rem}
    .mg-theme-card--system .mg-theme-name{flex:1}
    .mg-theme-mini{display:grid;grid-template-columns:24% 1fr 1fr;grid-template-rows:9px 16px 1fr;gap:3px;height:62px;padding:0 3px 3px 0;border-radius:.45rem;overflow:hidden;background:var(--mini-bg);border:1px solid var(--mini-line)}
    .mg-theme-mini i{display:block;border-radius:3px}
    .mg-theme-mini__side{grid-row:1/-1;background:var(--mini-side);border-radius:0!important;border-right:1px solid var(--mini-line)}
    .mg-theme-mini__bar{grid-column:2/-1;background:var(--mini-bar);border-radius:0 0 3px 3px!important}
    .mg-theme-mini__card{background:var(--mini-card);border:1px solid var(--mini-line)}
    .mg-theme-mini__chart{grid-column:2/-1;background:linear-gradient(160deg,transparent 46%,#B5524C 48%,#B5524C 54%,transparent 56%),var(--mini-card);border:1px solid var(--mini-line)}
    .mg-theme-mini--light{--mini-bg:#F7F6F2;--mini-side:#F2F0EB;--mini-bar:#F4E6E4;--mini-card:#FFFFFF;--mini-line:#E5E1DA}
    .mg-theme-mini--dark{--mini-bg:#1A1A19;--mini-side:#1F1F1E;--mini-bar:#222221;--mini-card:#262625;--mini-line:#3A3936}
    .mg-theme-mini--mocha{--mini-bg:#171312;--mini-side:#1C1715;--mini-bar:#B5524C;--mini-card:#211B19;--mini-line:#3A302D}
    .mg-theme-popover.dropdown-menu{width:420px;max-width:calc(100vw - 1.5rem);padding:.85rem}
    .mg-theme-popover h6{margin:0 0 .6rem;font-weight:700}
    .mg-theme-popover .mg-theme-status{margin:.5rem 0 0;font-size:.75rem;color:var(--color-text-muted);min-height:1em}
    .mg-theme-popover .mg-theme-status.is-error{color:var(--color-status-danger)}
</style>
<script>
    (function () {
        function sync() {
            var pref = window.MGAppearance ? window.MGAppearance.preference() : null;
            if (!pref) { return; }
            [].forEach.call(document.querySelectorAll('[data-mg-picker]'), function (group) {
                [].forEach.call(group.querySelectorAll('input[type="radio"]'), function (input) { input.checked = input.value === pref; });
                [].forEach.call(group.querySelectorAll('[data-mg-value]'), function (card) {
                    var on = card.getAttribute('data-mg-value') === pref;
                    card.setAttribute('aria-checked', on ? 'true' : 'false');
                    card.tabIndex = on ? 0 : -1;
                });
            });
        }
        function choose(value) { if (window.MGAppearance) { window.MGAppearance.choose(value); } }
        document.addEventListener('change', function (event) {
            var input = event.target;
            if (input && input.name === 'appearance' && input.closest('[data-mg-picker]')) { choose(input.value); }
        });
        document.addEventListener('click', function (event) {
            var card = event.target.closest && event.target.closest('[data-mg-picker] [data-mg-value]');
            if (card) { choose(card.getAttribute('data-mg-value')); }
        });
        // Arrow keys move and select within the popover's radio buttons, as native radios do.
        document.addEventListener('keydown', function (event) {
            var card = event.target.closest && event.target.closest('[data-mg-picker] [data-mg-value]');
            var step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
            if (!card || !step) { return; }
            var cards = [].slice.call(card.parentNode.querySelectorAll('[data-mg-value]'));
            var next = cards[(cards.indexOf(card) + step + cards.length) % cards.length];
            event.preventDefault();
            event.stopPropagation();
            next.focus();
            choose(next.getAttribute('data-mg-value'));
        }, true);
        // Fetch the Mocha stylesheets as soon as someone reaches for the picker, so choosing it paints at once.
        ['pointerover', 'focusin'].forEach(function (type) {
            document.addEventListener(type, function (event) {
                var target = event.target.closest && event.target.closest('[data-mg-picker], .mg-theme-item');
                if (target && window.MGAppearance) { window.MGAppearance.preload(); }
            });
        });
        document.addEventListener('mg:appearance', sync);
        document.addEventListener('mg:appearance-status', function (event) {
            [].forEach.call(document.querySelectorAll('[data-role="appearance-status"]'), function (status) {
                status.textContent = event.detail.text;
                status.classList.toggle('is-error', event.detail.error);
            });
        });
    })();
</script>
@endonce
