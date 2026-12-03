{{-- Where a form is offered: one card per Location the actor may reach (design:
     FormSettings.dc.html "Where it's offered"). Each toggle posts to the
     Location-scoped route, which runs the full gate chain again; the form submit
     flushes any pending autosave first (fb-nav-form). data-role contract kept. --}}
@if (count($locations) === 0)
    <p class="mb-0" data-role="forms-no-locations">You don't have access to any locations for this business.</p>
@else
    <div style="display:flex;flex-direction:column;gap:12px" data-role="forms-locations">
        @foreach ($locations as $location)
            @php
                $deployment = $deployments->get($location->id);
                $on = $deployment !== null && $deployment->is_enabled;
                $url = $on ? route('public.forms.show', [$deployment->uid]) : null;
                $embedCode = $on ? \App\Library\Forms\Embed\FormEmbedSnippet::html((string) $deployment->uid, (string) ($form->name ?? 'Form')) : null;
                $look = $on ? \App\Library\Forms\Embed\EmbedAppearance::from($deployment->embed_appearance) : null;
                $conf = $on ? \App\Library\Forms\Embed\EmbedConfirmation::from($deployment->embed_confirmation) : null;
                $answerFields = $on ? ($form->currentVersion()?->inputFields() ?? []) : [];
            @endphp
            <div class="mgf-loc" data-location="{{ $location->uid }}">
                <div class="mgf-loc-head">
                    <b>{{ $location->name ?: 'Unnamed location' }}@if ($location->isArchived()) <span class="mgf-pill">Archived</span>@endif</b>
                    <span class="mgf-offered {{ $on ? '' : 'is-off' }}">{{ $on ? 'Offered' : 'Not offered' }}</span>
                    <form method="POST" action="{{ route('customer.workspaces.businesses.forms.locations.set', array_merge($formScope, [$location->uid])) }}" class="fb-nav-form">
                        @csrf
                        <input type="hidden" name="enabled" value="{{ $on ? 0 : 1 }}">
                        <button type="submit" class="mgf-btn is-sm is-outline" data-role="forms-location-toggle">{{ $on ? 'Stop offering here' : 'Offer here' }}</button>
                    </form>
                </div>
                @if ($on)
                    <div class="mgf-loc-body" data-role="forms-embed">
                        <div class="mgf-link-box">
                            <span><a href="{{ $url }}" data-role="forms-public-link" target="_blank" rel="noopener" style="color:inherit">{{ $url }}</a></span>
                            <button type="button" class="mgf-btn is-sm is-outline" data-copy="{{ $url }}">@include('customer.business.forms._icon', ['n' => 'copy', 'style' => 'width:14px;height:14px']) Copy link</button>
                        </div>
                        <div class="mgf-embed-steps" data-role="forms-embed-steps">
                            <b>Put this form on your own website</b>
                            <ol style="margin:6px 0 10px 18px;padding:0">
                                <li>Enter the page where the form will appear, then press <b>Save website</b>.</li>
                                <li>Press <b>Copy embed code</b>.</li>
                                <li>Paste it into an HTML / custom code block on that page (WordPress, Squarespace, Wix or any site).</li>
                            </ol>
                            @php $embedRoute = route('customer.workspaces.businesses.forms.locations.embed-origins', array_merge($formScope, [$location->uid])); $origins = $deployment->external_origins ?? []; @endphp
                            <form method="POST" action="{{ $embedRoute }}" class="fb-nav-form" data-role="forms-embed-origin-add" style="display:flex;gap:8px;flex-wrap:wrap">
                                @csrf
                                <input type="hidden" name="action" value="add">
                                <input type="text" name="website_url" class="form-control" style="flex:1;min-width:220px" placeholder="https://www.yoursite.com/contact" aria-label="Your website page address" data-role="forms-embed-origin-input" required>
                                <button type="submit" class="mgf-btn is-sm is-outline" data-role="forms-embed-origin-save">Save website</button>
                            </form>
                            <p class="mb-1" style="font-size:12px;opacity:.75">Only the exact address saved here can show the form. <b>www.yoursite.com</b> and <b>yoursite.com</b> are different &mdash; add both if you use both.</p>
                            @if (count($origins) > 0)
                                <ul style="list-style:none;margin:6px 0 10px;padding:0" data-role="forms-embed-origins">
                                    @foreach ($origins as $origin)
                                        <li style="display:flex;gap:8px;align-items:center;margin-bottom:4px">
                                            <code data-role="forms-embed-origin">{{ $origin }}</code>
                                            <form method="POST" action="{{ $embedRoute }}" class="fb-nav-form">
                                                @csrf
                                                <input type="hidden" name="action" value="remove">
                                                <input type="hidden" name="website_url" value="{{ $origin }}">
                                                <button type="submit" class="mgf-btn is-sm is-outline" data-role="forms-embed-origin-remove">Remove</button>
                                            </form>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="mb-2" style="font-size:12px" data-role="forms-embed-origins-empty">No websites saved yet &mdash; the form will only display on MotionGrove until you save one.</p>
                            @endif
                        </div>
                        @php $appearanceRoute = route('customer.workspaces.businesses.forms.locations.embed-appearance', array_merge($formScope, [$location->uid])); @endphp
                        <form method="POST" action="{{ $appearanceRoute }}" class="fb-nav-form mgf-embed-appearance" data-role="forms-embed-appearance" style="margin:10px 0">
                            @csrf
                            <b>How it looks on your website</b>
                            <fieldset style="border:0;margin:6px 0;padding:0">
                                <legend class="sr-only">Background</legend>
                                @foreach (['current' => 'Current appearance (card on its own page colour)', 'transparent' => 'Transparent background (your page shows through)', 'solid' => 'A specific background colour'] as $value => $label)
                                    <label style="display:block;margin:2px 0"><input type="radio" name="mode" value="{{ $value }}" @checked($look->mode === $value)> {{ $label }}</label>
                                @endforeach
                                <label style="display:block;margin:6px 0 0">Background colour <input type="color" name="background" value="{{ $look->background }}" aria-label="Background colour (used with a specific background colour)"></label>
                            </fieldset>
                            <div style="display:flex;gap:16px;flex-wrap:wrap;margin:6px 0">
                                <label>Text <select name="text" class="form-control" style="display:inline-block;width:auto">
                                    <option value="dark" @selected($look->text === 'dark')>Dark text (for light backgrounds)</option>
                                    <option value="light" @selected($look->text === 'light')>Light text (for dark backgrounds)</option>
                                </select></label>
                                <label>Fields and controls <select name="controls" class="form-control" style="display:inline-block;width:auto">
                                    <option value="light" @selected($look->controls === 'light')>Light fields</option>
                                    <option value="dark" @selected($look->controls === 'dark')>Dark fields</option>
                                </select></label>
                            </div>
                            <label style="display:block;margin:6px 0"><input type="hidden" name="hide_header" value="0"><input type="checkbox" name="hide_header" value="1" @checked($look->hideHeader)> Hide the form title and description (my page already has a heading)</label>
                            <p class="mb-2" style="font-size:12px;opacity:.75">Applies to the embedded form only; the form's own link is unchanged. If your page sets a dark colour scheme, a transparent form may show a solid backdrop &mdash; pick the matching background colour instead. Appearance changes apply to code you have already pasted that includes <code>?embed=1</code>; code copied before this update needs to be copied again once.</p>
                            <button type="submit" class="mgf-btn is-sm is-outline" data-role="forms-embed-appearance-save">Save appearance</button>
                        </form>
                        @php $confirmationRoute = route('customer.workspaces.businesses.forms.locations.embed-confirmation', array_merge($formScope, [$location->uid])); @endphp
                        <form method="POST" action="{{ $confirmationRoute }}" class="fb-nav-form mgf-embed-confirmation" data-role="forms-embed-confirmation" style="margin:10px 0">
                            @csrf
                            <b>After someone submits (embedded form only)</b>
                            <p class="mb-1" style="font-size:12px;opacity:.75">The thank-you message from the form is always shown. Everything below is optional: leave a part empty and it does not appear.</p>
                            <fieldset style="border:0;margin:8px 0;padding:0">
                                <legend style="font-size:13px;font-weight:600">Show these answers back, in this order</legend>
                                @for ($slot = 0; $slot < \App\Library\Forms\Embed\EmbedConfirmation::MAX_SUMMARY; $slot++)
                                    <select name="summary[]" class="form-control" style="margin:2px 0;max-width:340px" aria-label="Answer row {{ $slot + 1 }}">
                                        <option value="">{{ $slot === 0 ? 'None' : '(empty)' }}</option>
                                        @foreach ($answerFields as $field)
                                            <option value="{{ $field['key'] }}" @selected(($conf->summary[$slot] ?? null) === $field['key'])>{{ $field['label'] }}</option>
                                        @endforeach
                                    </select>
                                @endfor
                                <span class="d-block" style="font-size:12px;opacity:.75">Only the fields you pick are shown, with the answer the visitor just gave. Empty answers are skipped.</span>
                            </fieldset>
                            <fieldset style="border:0;margin:8px 0;padding:0">
                                <legend style="font-size:13px;font-weight:600">What happens next</legend>
                                @for ($n = 0; $n < \App\Library\Forms\Embed\EmbedConfirmation::MAX_STEPS; $n++)
                                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin:3px 0">
                                        <input type="text" name="steps[{{ $n }}][title]" class="form-control" style="flex:1;min-width:180px" maxlength="80" placeholder="Step {{ $n + 1 }} title" aria-label="Step {{ $n + 1 }} title" value="{{ $conf->steps[$n]['title'] ?? '' }}">
                                        <input type="text" name="steps[{{ $n }}][text]" class="form-control" style="flex:2;min-width:220px" maxlength="240" placeholder="Step {{ $n + 1 }} detail (for example your response time)" aria-label="Step {{ $n + 1 }} detail" value="{{ $conf->steps[$n]['text'] ?? '' }}">
                                    </div>
                                @endfor
                            </fieldset>
                            <fieldset style="border:0;margin:8px 0;padding:0">
                                <legend style="font-size:13px;font-weight:600">Buttons</legend>
                                @foreach (['primary' => 'Main button', 'secondary' => 'Second button'] as $slot => $slotLabel)
                                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin:3px 0">
                                        <input type="text" name="actions[{{ $slot }}][label]" class="form-control" style="flex:1;min-width:160px" maxlength="40" placeholder="{{ $slotLabel }} label" aria-label="{{ $slotLabel }} label" value="{{ $conf->actions[$slot]['label'] }}">
                                        <input type="text" name="actions[{{ $slot }}][url]" class="form-control" style="flex:2;min-width:220px" maxlength="2048" placeholder="https://…, mailto:…, tel:… or sms:…" aria-label="{{ $slotLabel }} destination" value="{{ $conf->actions[$slot]['url'] }}">
                                    </div>
                                @endforeach
                                <span class="d-block" style="font-size:12px;opacity:.75">A button appears only when it has both a label and a destination.</span>
                            </fieldset>
                            <button type="submit" class="mgf-btn is-sm is-outline" data-role="forms-embed-confirmation-save">Save confirmation</button>
                        </form>
                        <button type="button" class="mgf-btn is-outline" data-copy="{{ $embedCode }}" data-role="forms-embed-copy">@include('customer.business.forms._icon', ['n' => 'code']) Copy embed code</button>
                        <input type="text" class="sr-only" readonly value="{{ $embedCode }}" data-role="forms-embed-code" aria-label="Embed code for {{ $location->name ?: 'this location' }}" tabindex="-1">
                    </div>
                @endif
            </div>
        @endforeach
    </div>
@endif
