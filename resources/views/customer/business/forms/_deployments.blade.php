{{-- Where a form is offered (design: "Form settings — where it's offered"). One panel per Location the actor
     may reach, switched with the Location picker in the header. Every control posts to the Location-scoped
     route, which runs the full gate chain again; each form submit flushes any pending autosave first
     (fb-nav-form). The data-role contract and every posted field name are unchanged. --}}
@if (count($locations) === 0)
    <p class="mb-0" data-role="forms-no-locations">You don't have access to any locations for this business.</p>
@else
    @php $showPicker = count($locations) > 1; @endphp
    <div class="mgw" data-role="forms-locations">
        @foreach ($locations as $location)
            @php
                $deployment = $deployments->get($location->id);
                $on = $deployment !== null && $deployment->is_enabled;
                $url = $on ? route('public.forms.show', [$deployment->uid]) : null;
                $embedCode = $on ? \App\Library\Forms\Embed\FormEmbedSnippet::html((string) $deployment->uid, (string) ($form->name ?? 'Form')) : null;
                $look = $on ? \App\Library\Forms\Embed\EmbedAppearance::from($deployment->embed_appearance) : null;
                $conf = $on ? \App\Library\Forms\Embed\EmbedConfirmation::from($deployment->embed_confirmation) : null;
                $answerFields = $on ? ($form->currentVersion()?->inputFields() ?? []) : [];
                $locName = $location->name ?: 'Unnamed location';
            @endphp
            <section class="mgw-panel" data-location="{{ $location->uid }}" @if (! $loop->first) hidden @endif>
                <header class="mgw-head">
                    <div class="mgw-head-t">
                        <h3>Where it's offered</h3>
                        <span>Each location gets its own link, so you know where every response came from.</span>
                    </div>
                    @if ($showPicker)
                        <label class="mgw-picker">
                            <span class="sr-only">Location</span>
                            <select data-role="forms-location-picker" aria-label="Location">
                                @foreach ($locations as $opt)
                                    <option value="{{ $opt->uid }}" @selected($opt->uid === $location->uid)>{{ $opt->name ?: 'Unnamed location' }}</option>
                                @endforeach
                            </select>
                            @include('customer.business.forms._icon', ['n' => 'down', 'style' => 'width:14px;height:14px'])
                        </label>
                    @else
                        <span class="mgw-picker is-static"><b>{{ $locName }}</b></span>
                    @endif
                    @if ($location->isArchived())<span class="mgf-pill">Archived</span>@endif
                    <span class="mgw-state {{ $on ? 'is-on' : '' }} mgf-offered {{ $on ? '' : 'is-off' }}">{{ $on ? 'Offered' : 'Not offered' }}</span>
                    @if ($on)
                        <details class="mgw-more">
                            <summary class="mgw-ib" aria-label="More: stop offering here">@include('customer.business.forms._icon', ['n' => 'dots', 'style' => 'width:17px;height:17px'])</summary>
                            <div class="mgw-menu">
                                <form method="POST" action="{{ route('customer.workspaces.businesses.forms.locations.set', array_merge($formScope, [$location->uid])) }}" class="fb-nav-form">
                                    @csrf
                                    <input type="hidden" name="enabled" value="0">
                                    <button type="submit" data-role="forms-location-toggle">Stop offering here</button>
                                </form>
                            </div>
                        </details>
                    @else
                        <form method="POST" action="{{ route('customer.workspaces.businesses.forms.locations.set', array_merge($formScope, [$location->uid])) }}" class="fb-nav-form">
                            @csrf
                            <input type="hidden" name="enabled" value="1">
                            <button type="submit" class="mgf-btn is-primary" data-role="forms-location-toggle">Offer here</button>
                        </form>
                    @endif
                </header>

                @if ($on)
                    @php
                        $embedRoute = route('customer.workspaces.businesses.forms.locations.embed-origins', array_merge($formScope, [$location->uid]));
                        $origins = $deployment->external_origins ?? [];
                        $appearanceRoute = route('customer.workspaces.businesses.forms.locations.embed-appearance', array_merge($formScope, [$location->uid]));
                        $confirmationRoute = route('customer.workspaces.businesses.forms.locations.embed-confirmation', array_merge($formScope, [$location->uid]));
                        $maxSteps = \App\Library\Forms\Embed\EmbedConfirmation::MAX_STEPS;
                        $maxSummary = \App\Library\Forms\Embed\EmbedConfirmation::MAX_SUMMARY;
                        $filledSteps = max(1, count($conf->steps));
                    @endphp
                    <div data-role="forms-embed">
                        {{-- 1 + 2 --}}
                        <div class="mgw-sec mgw-two">
                            <div class="mgw-col">
                                <span class="mgw-h"><span class="mgw-n">1</span><b>Share the link</b></span>
                                <span class="mgw-mut">For Instagram bios, texts and emails.</span>
                                <div class="mgw-linkrow">
                                    <div class="mgw-in mgw-mono"><a href="{{ $url }}" data-role="forms-public-link" target="_blank" rel="noopener" title="{{ $url }}">{{ $url }}</a></div>
                                    <button type="button" class="mgf-btn is-outline" data-copy="{{ $url }}">@include('customer.business.forms._icon', ['n' => 'copy', 'style' => 'width:15px;height:15px']) Copy link</button>
                                </div>
                            </div>
                            <div class="mgw-col" data-role="forms-embed-steps">
                                <span class="mgw-h"><span class="mgw-n">2</span><b>Websites allowed to show it</b></span>
                                <span class="mgw-mut">Add each address exactly. <b>www.yoursite.com</b> and <b>yoursite.com</b> count separately.</span>
                                <div class="mgw-chips" @if (count($origins) > 0) data-role="forms-embed-origins" @endif>
                                    @foreach ($origins as $origin)
                                        <form method="POST" action="{{ $embedRoute }}" class="fb-nav-form mgw-chip">
                                            @csrf
                                            <input type="hidden" name="action" value="remove">
                                            <input type="hidden" name="website_url" value="{{ $origin }}">
                                            @include('customer.business.forms._icon', ['n' => 'link', 'style' => 'width:14px;height:14px;color:#8A817C'])
                                            <span data-role="forms-embed-origin">{{ $origin }}</span>
                                            <button type="submit" class="mgw-x" aria-label="Remove {{ $origin }}" data-role="forms-embed-origin-remove">@include('customer.business.forms._icon', ['n' => 'x', 'style' => 'width:13px;height:13px'])</button>
                                        </form>
                                    @endforeach
                                    <form method="POST" action="{{ $embedRoute }}" class="fb-nav-form mgw-chip is-add" data-role="forms-embed-origin-add">
                                        @csrf
                                        <input type="hidden" name="action" value="add">
                                        @include('customer.business.forms._icon', ['n' => 'plus', 'style' => 'width:14px;height:14px'])
                                        <input type="text" name="website_url" placeholder="https://www.yoursite.com/contact" aria-label="Your website page address" data-role="forms-embed-origin-input" required>
                                        <button type="submit" class="mgw-add" data-role="forms-embed-origin-save">Save website</button>
                                    </form>
                                </div>
                                @if (count($origins) === 0)
                                    <p class="mgw-mut mb-0" data-role="forms-embed-origins-empty">No websites saved yet &mdash; the form will only display on MotionGrove until you save one.</p>
                                @endif
                            </div>
                        </div>

                        {{-- 3 --}}
                        <form method="POST" action="{{ $appearanceRoute }}" class="fb-nav-form mgw-sec mgw-appearance" data-role="forms-embed-appearance">
                            @csrf
                            <span class="mgw-h"><span class="mgw-n">3</span><b>How it looks on your site</b></span>
                            <fieldset class="mgw-opts">
                                <legend class="sr-only">Background</legend>
                                @foreach ([
                                    'current' => ['Card', 'White card on its own', 'mgw-pv-card'],
                                    'transparent' => ['Transparent', 'Your page shows through', 'mgw-pv-clear'],
                                    'solid' => ['Custom colour', 'Match a dark site', 'mgw-pv-solid'],
                                ] as $value => [$label, $desc, $cls])
                                    <label class="mgw-opt {{ $look->mode === $value ? 'is-on' : '' }}">
                                        <input type="radio" name="mode" value="{{ $value }}" @checked($look->mode === $value)>
                                        <span class="mgw-pv {{ $cls }}" @if ($value === 'solid') style="background:{{ $look->background }}" @endif>
                                            @if ($value === 'current')<i class="mgw-pv-box"></i>@else<i></i><i></i><i class="mgw-pv-btn"></i>@endif
                                        </span>
                                        <span class="mgw-opt-t"><b>{{ $label }}</b>@include('customer.business.forms._icon', ['n' => 'check', 'style' => 'width:15px;height:15px'])</span>
                                        <span class="mgw-mut">{{ $desc }}</span>
                                    </label>
                                @endforeach
                            </fieldset>
                            <label class="mgw-color">Background colour <input type="color" name="background" value="{{ $look->background }}" aria-label="Background colour (used with Custom colour)"></label>
                            <div class="mgw-row">
                                <div class="mgw-seg-wrap"><span class="mgw-lab">Text</span>
                                    <div class="mgw-seg" role="radiogroup" aria-label="Text">
                                        <label><input type="radio" name="text" value="dark" @checked($look->text === 'dark')><span>Dark</span></label>
                                        <label><input type="radio" name="text" value="light" @checked($look->text === 'light')><span>Light</span></label>
                                    </div></div>
                                <div class="mgw-seg-wrap"><span class="mgw-lab">Fields</span>
                                    <div class="mgw-seg" role="radiogroup" aria-label="Fields and controls">
                                        <label><input type="radio" name="controls" value="light" @checked($look->controls === 'light')><span>Light</span></label>
                                        <label><input type="radio" name="controls" value="dark" @checked($look->controls === 'dark')><span>Dark</span></label>
                                    </div></div>
                                <label class="mgw-check"><input type="hidden" name="hide_header" value="0"><input type="checkbox" name="hide_header" value="1" @checked($look->hideHeader)><span class="mgw-box">@include('customer.business.forms._icon', ['n' => 'check', 'style' => 'width:13px;height:13px'])</span> Hide title and intro (my page has its own heading)</label>
                            </div>
                            <div class="mgw-tip">@include('customer.business.forms._icon', ['n' => 'info', 'style' => 'width:16px;height:16px;flex:none;color:#8A817C'])<span>If your site is dark, pick <b>Custom colour</b> and match it, so the form doesn't show a light box. Appearance changes apply to code you have already pasted that includes <code>?embed=1</code>; code copied before this update needs to be copied again once.</span></div>
                            <div><button type="submit" class="mgf-btn is-outline is-sm" data-role="forms-embed-appearance-save">Save appearance</button></div>
                        </form>

                        {{-- 4 --}}
                        <form method="POST" action="{{ $confirmationRoute }}" class="fb-nav-form mgw-sec mgw-confirm" data-role="forms-embed-confirmation" data-max-summary="{{ $maxSummary }}">
                            @csrf
                            <div class="mgw-confirm-form">
                                <span class="mgw-h"><span class="mgw-n">4</span><b>After someone submits</b><span class="mgw-mut">· embedded form only</span></span>
                                <p class="mgw-mut mb-0">The thank-you message from the form is always shown. Everything below is optional: leave a part empty and it does not appear.</p>

                                <div class="mgw-grp">
                                    <span class="mgw-lab">Show their answers back</span>
                                    <div class="mgw-chips" data-summary-chips>
                                        @foreach ($answerFields as $field)
                                            @php $picked = in_array($field['key'], $conf->summary, true); @endphp
                                            <button type="button" class="mgw-pick {{ $picked ? 'is-on' : '' }}" data-key="{{ $field['key'] }}" title="{{ $field['label'] }}" aria-pressed="{{ $picked ? 'true' : 'false' }}">@include('customer.business.forms._icon', ['n' => 'check', 'style' => 'width:13px;height:13px']){{ $field['label'] }}</button>
                                        @endforeach
                                    </div>
                                    <div data-summary-inputs>
                                        @foreach ($conf->summary as $key)<input type="hidden" name="summary[]" value="{{ $key }}">@endforeach
                                    </div>
                                    <span class="mgw-mut">Tap to pick, in the order you want them shown. Empty answers are skipped.</span>
                                </div>

                                <div class="mgw-grp" data-steps>
                                    <span class="mgw-lab">What happens next</span>
                                    @for ($n = 0; $n < $maxSteps; $n++)
                                        <div class="mgw-step" data-step @if ($n >= $filledSteps) hidden @endif>
                                            <span class="mgw-n" data-step-n>{{ $n + 1 }}</span>
                                            <input type="text" name="steps[{{ $n }}][title]" class="mgw-in" maxlength="80" placeholder="Step {{ $n + 1 }} title" aria-label="Step {{ $n + 1 }} title" value="{{ $conf->steps[$n]['title'] ?? '' }}">
                                            <input type="text" name="steps[{{ $n }}][text]" class="mgw-in is-wide" maxlength="240" placeholder="Detail (for example your response time)" aria-label="Step {{ $n + 1 }} detail" value="{{ $conf->steps[$n]['text'] ?? '' }}">
                                            <button type="button" class="mgw-ib is-bare" data-step-remove aria-label="Remove step {{ $n + 1 }}">@include('customer.business.forms._icon', ['n' => 'x', 'style' => 'width:16px;height:16px'])</button>
                                        </div>
                                    @endfor
                                    <button type="button" class="mgf-btn is-outline is-sm mgw-addstep" data-step-add>@include('customer.business.forms._icon', ['n' => 'plus', 'style' => 'width:14px;height:14px']) Add step</button>
                                </div>

                                <div class="mgw-grp">
                                    <span class="mgw-lab">Buttons <span class="mgw-mut">· optional</span></span>
                                    @foreach (['primary' => 'Main button', 'secondary' => 'Second button'] as $slot => $slotLabel)
                                        <div class="mgw-btnrow">
                                            <input type="text" name="actions[{{ $slot }}][label]" class="mgw-in" maxlength="40" placeholder="{{ $slotLabel }} label" aria-label="{{ $slotLabel }} label" value="{{ $conf->actions[$slot]['label'] }}">
                                            <input type="text" name="actions[{{ $slot }}][url]" class="mgw-in is-wide" maxlength="2048" placeholder="https://…, mailto:…, tel:… or sms:…" aria-label="{{ $slotLabel }} destination" value="{{ $conf->actions[$slot]['url'] }}">
                                        </div>
                                    @endforeach
                                    <span class="mgw-mut">A button appears only when it has both a label and a destination.</span>
                                </div>
                                <div><button type="submit" class="mgf-btn is-outline is-sm" data-role="forms-embed-confirmation-save">Save confirmation</button></div>
                            </div>

                            <aside class="mgw-seen" aria-label="What visitors see">
                                <span class="mgw-lab">@include('customer.business.forms._icon', ['n' => 'eye', 'style' => 'width:15px;height:15px']) What visitors see</span>
                                <div class="mgw-stage" data-preview-stage>
                                    <div class="mgw-ty">
                                        <span class="mgw-ty-ic">@include('customer.business.forms._icon', ['n' => 'check', 'style' => 'width:18px;height:18px'])</span>
                                        <b class="mgw-ty-h">Your thank-you message appears here.</b>
                                        <div class="mgw-ty-rows" data-preview-rows></div>
                                        <div class="mgw-ty-steps" data-preview-steps></div>
                                        <div class="mgw-ty-btns" data-preview-btns></div>
                                    </div>
                                </div>
                                <span class="mgw-example">Example answers</span>
                            </aside>
                        </form>

                        {{-- 5 --}}
                        <div class="mgw-foot">
                            <span class="mgw-h"><span class="mgw-n">5</span><b>Put it on your site</b></span>
                            <span class="mgw-mut mgw-foot-t">Paste into an HTML or custom code block (WordPress, Squarespace, Wix). Changed the look? Copy it again once.</span>
                            <button type="button" class="mgf-btn is-primary" data-copy="{{ $embedCode }}" data-role="forms-embed-copy">@include('customer.business.forms._icon', ['n' => 'code', 'style' => 'width:16px;height:16px']) Copy embed code</button>
                            <input type="text" class="sr-only" readonly value="{{ $embedCode }}" data-role="forms-embed-code" aria-label="Embed code for {{ $locName }}" tabindex="-1">
                        </div>
                    </div>
                @endif
            </section>
        @endforeach
    </div>

    <script>
    (function () {
        var root = document.querySelector('[data-role="forms-locations"]');
        if (!root) { return; }

        // Location picker: show one location's panel at a time.
        [].forEach.call(root.querySelectorAll('[data-role="forms-location-picker"]'), function (sel) {
            sel.addEventListener('change', function () {
                [].forEach.call(root.querySelectorAll('.mgw-panel'), function (p) { p.hidden = p.getAttribute('data-location') !== sel.value; });
                [].forEach.call(root.querySelectorAll('[data-role="forms-location-picker"]'), function (o) { o.value = sel.value; });
            });
        });

        [].forEach.call(root.querySelectorAll('[data-role="forms-embed-appearance"]'), function (f) {
            f.addEventListener('change', function () {
                [].forEach.call(f.querySelectorAll('.mgw-opt'), function (o) { o.classList.toggle('is-on', o.querySelector('input').checked); });
                var c = f.querySelector('input[type=color]'), s = f.querySelector('.mgw-pv-solid');
                if (c && s) { s.style.background = c.value; }
            });
        });

        [].forEach.call(root.querySelectorAll('[data-role="forms-embed-confirmation"]'), function (f) {
            var max = parseInt(f.getAttribute('data-max-summary'), 10) || 8;
            var inputs = f.querySelector('[data-summary-inputs]');
            var rowsEl = f.querySelector('[data-preview-rows]'), stepsEl = f.querySelector('[data-preview-steps]'), btnsEl = f.querySelector('[data-preview-btns]');
            var steps = [].slice.call(f.querySelectorAll('[data-step]'));
            var examples = ['Dana R.', 'Dec 17', 'Hotel ballroom', 'Corporate', '120', '+1 601 555 0142', 'dana@example.com', 'Looking forward to it'];

            function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text !== undefined) { e.textContent = text; } return e; }

            function render() {
                rowsEl.textContent = ''; stepsEl.textContent = ''; btnsEl.textContent = '';
                [].forEach.call(inputs.querySelectorAll('input'), function (inp, i) {
                    var chip = f.querySelector('.mgw-pick[data-key="' + inp.value + '"]');
                    if (!chip) { return; }
                    var r = el('div', 'mgw-ty-row'); r.appendChild(el('span', '', chip.textContent.trim().slice(0, 24))); r.appendChild(document.createTextNode(examples[i % examples.length])); rowsEl.appendChild(r);
                });
                var n = 0;
                steps.forEach(function (s) {
                    if (s.hidden) { return; }
                    var ins = s.querySelectorAll('input'); var t = ins[0].value.trim(), d = ins[1].value.trim();
                    if (!t && !d) { return; }
                    n++; var w = el('div', 'mgw-ty-step'); w.appendChild(el('span', 'mgw-ty-num', String(n)));
                    var b = el('span'); b.appendChild(el('b', '', t)); b.appendChild(el('span', 'mgw-ty-sub', d)); w.appendChild(b); stepsEl.appendChild(w);
                });
                ['primary', 'secondary'].forEach(function (slot, i) {
                    var l = f.querySelector('[name="actions[' + slot + '][label]"]').value.trim(), u = f.querySelector('[name="actions[' + slot + '][url]"]').value.trim();
                    if (l && u) { btnsEl.appendChild(el('span', 'mgw-ty-btn' + (i === 0 ? ' is-main' : ''), l)); }
                });
            }

            function renumber() {
                var n = 0;
                steps.forEach(function (s) { if (!s.hidden) { n++; s.querySelector('[data-step-n]').textContent = n; } });
                f.querySelector('[data-step-add]').hidden = steps.every(function (s) { return !s.hidden; });
            }

            f.querySelector('[data-summary-chips]').addEventListener('click', function (e) {
                var b = e.target.closest ? e.target.closest('.mgw-pick') : null; if (!b) { return; }
                var key = b.getAttribute('data-key'), on = b.getAttribute('aria-pressed') === 'true';
                if (on) {
                    [].forEach.call(inputs.querySelectorAll('input'), function (i) { if (i.value === key) { i.remove(); } });
                } else {
                    if (inputs.querySelectorAll('input').length >= max) { return; }
                    var h = document.createElement('input'); h.type = 'hidden'; h.name = 'summary[]'; h.value = key; inputs.appendChild(h);
                }
                b.setAttribute('aria-pressed', on ? 'false' : 'true'); b.classList.toggle('is-on', !on); render();
            });

            f.querySelector('[data-step-add]').addEventListener('click', function () {
                var next = steps.filter(function (s) { return s.hidden; })[0];
                if (next) { next.hidden = false; renumber(); next.querySelector('input').focus(); }
            });
            [].forEach.call(f.querySelectorAll('[data-step-remove]'), function (b) {
                b.addEventListener('click', function () {
                    var s = b.closest('[data-step]'); [].forEach.call(s.querySelectorAll('input'), function (i) { i.value = ''; });
                    // Keep at least one visible row.
                    if (steps.filter(function (x) { return !x.hidden; }).length > 1) { s.hidden = true; }
                    renumber(); render();
                });
            });
            f.addEventListener('input', render);
            renumber(); render();
        });
    })();
    </script>
@endif
