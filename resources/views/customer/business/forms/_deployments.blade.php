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
                $embedCode = $url ? '<iframe src="'.$url.'" title="'.e($form->name ?? 'Form').'" width="100%" height="720" style="border:0" loading="lazy"></iframe>' : null;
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
                        <button type="button" class="mgf-btn is-outline" data-copy="{{ $embedCode }}" data-role="forms-embed-copy">@include('customer.business.forms._icon', ['n' => 'code']) Copy embed code</button>
                        <input type="text" class="sr-only" readonly value="{{ $embedCode }}" data-role="forms-embed-code" aria-label="Embed code for {{ $location->name ?: 'this location' }}" tabindex="-1">
                    </div>
                @endif
            </div>
        @endforeach
    </div>
@endif
