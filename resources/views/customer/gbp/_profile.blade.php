{{-- One business's Google profile, shared by the agency screen and the self-managed screen. $post($name, $extra) builds action URLs. --}}
<style>.mgseo select.in,.mgseo input.in{max-width:100%}.mgseo form label{max-width:100%}</style>
    <div class="card" data-section="readiness">
        <div class="ch"><h2>Setup and readiness</h2><span class="pill {{ $readiness['automatic'] ? 'g' : 'a' }}">{{ $readiness['automatic'] ? 'Runs automatically' : 'Does not run automatically' }}</span></div>
        <div class="list">
            @foreach($readiness['steps'] as $step)
                <div class="chk"><span class="pill {{ $step['ok'] ? 'g' : 'a' }}">{{ $step['ok'] ? 'OK' : 'To do' }}</span>
                    <span class="sp">{{ $step['label'] }}<br><span class="mut sm">{{ $step['note'] }}</span></span></div>
            @endforeach
        </div>
        <div class="pad">
            @if($blockers !== [])
                <div data-section="blockers"><b>What is stopping automation</b>
                    @foreach($blockers as $b)<div class="chk"><span class="pill {{ $b['severity'] === 'blocking' ? 'r' : 'a' }}">{{ $b['severity'] === 'blocking' ? 'Blocked' : 'Check' }}</span>
                        <span class="sp">{{ $b['problem'] }}<br><span class="mut sm">{{ $b['fix'] }}</span></span></div>@endforeach
                </div>
            @endif
            <p class="note">Next: {{ $readiness['next'] }}</p>
            <a class="btn s" href="{{ $post('preview') }}">Preview the next 30 days</a>
        </div>
    </div>

    @if(! $audit)
        <div class="banner a"><span>This profile has not been read yet. It needs a connected, verified Google location; the daily check then fills in this page.</span></div>
    @endif

    <div class="g2">
        <form method="POST" action="{{ $post('settings') }}" class="card">@csrf
            <div class="ch"><h2>Mode and writing</h2></div>
            <div class="pad">
                <label>Mode <select class="in" name="mode">@foreach(\App\Library\GbpAutopilot\GbpSettings::MODES as $key => $label)<option value="{{ $key }}" @selected(($mode === 'autopilot' && ! $autopilotAvailable ? 'assisted' : $mode) === $key) @disabled($key === 'autopilot' && ! $autopilotAvailable)>{{ $label }}{{ $key === 'autopilot' && ! $autopilotAvailable ? ' (not available)' : '' }}</option>@endforeach</select></label>
                @unless($autopilotAvailable)<p class="note">{{ \App\Library\GbpAutopilot\Authorizations::NOT_AVAILABLE }}</p>@endunless
                <p class="note">Manual: recommendations only, nothing is sent to Google. Assisted: changes are prepared and wait for approval. Autopilot: only what is authorized below runs on its own.</p>
                @include('customer.agency.seo._gbp-preferences', ['values' => $options, 'noticeFor' => true])
                <div style="margin-top:10px"><button class="btn p">Save</button></div>
            </div>
        </form>

        <div class="card">
            <div class="ch"><h2>Autopilot authorizations</h2></div>
            <div class="list">
                @foreach(\App\Library\GbpAutopilot\Authorizations::OPERATIONS as $key => [$label, $term, $min, $max, $default])
                    @php $grant = $grants[$key]; @endphp
                    <div class="pad">
                        <div class="mgrow"><b class="sp">{{ $label }}</b><span class="pill {{ $grant ? 'g' : 'a' }}">{{ $grant ? 'Authorized' : 'Off' }}</span></div>
                        @if($grant)
                            <p class="mut sm">{{ sprintf(['max_per_week' => 'Up to %d a week', 'max_per_month' => 'Up to %d a month', 'min_rating' => 'Reviews of %d stars or more'][$term], $grant->terms[$term] ?? $default) }}
                                · {{ $grant->granted_at?->format('M j, Y') }}{{ $grant->expires_at ? ' · valid to '.\Illuminate\Support\Carbon::parse($grant->expires_at)->format('M j, Y') : '' }} · {{ $grant->consent_note }}</p>
                            <form method="POST" action="{{ $post('revoke') }}">@csrf<input type="hidden" name="operation" value="{{ $key }}"><button class="btn s d">Stop this</button></form>
                        @elseif($isOwner && $autopilotAvailable)
                            <details><summary>Authorize</summary>
                                <form method="POST" action="{{ $post('authorize') }}">@csrf<input type="hidden" name="operation" value="{{ $key }}">
                                    <label>{{ ['max_per_week' => 'Most per week', 'max_per_month' => 'Most per month', 'min_rating' => 'Lowest star rating'][$term] }} <input class="in" type="number" name="limit" min="{{ $min }}" max="{{ $max }}" value="{{ $default }}"></label>
                                    <label style="display:block;margin-top:6px">{{ $self ? 'Your note (who agreed and when)' : 'How the client agreed' }} <input class="in" name="consent_note" maxlength="300" required style="width:100%"></label>
                                    <label class="chk"><input type="checkbox" class="cb" name="confirmed" value="1" required><span class="sp">{{ $self ? 'I agree that MotionGrove may do this without asking each time.' : 'The client has specifically agreed to this.' }}</span></label>
                                    <button class="btn s p">Authorize</button>
                                </form>
                            </details>
                        @else
                            <p class="mut sm">{{ $self ? 'Only the account owner can authorize this.' : 'Only the agency owner can authorize this.' }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="g2">
        <div class="card"><div class="ch"><h2>Completeness</h2></div>
            @if($completeness === [])
                <div class="empty">Not read yet.</div>
            @else
                <div class="list">@foreach($completeness as $check)
                    <div class="chk"><span class="pill {{ $check['ok'] === null ? 'b' : ($check['ok'] ? 'g' : 'a') }}">{{ $check['ok'] === null ? 'Unknown' : ($check['ok'] ? 'OK' : 'Missing') }}</span>
                        <span class="sp">{{ $check['label'] }}@if($check['note'] !== '')<br><span class="mut sm">{{ $check['note'] }}</span>@endif</span></div>
                @endforeach</div>
            @endif
        </div>

        <div class="card"><div class="ch"><h2>Recommendations</h2></div><div class="pad">
            @forelse($compare['gaps'] as $gap)<p>{{ $gap }}</p>@empty<p class="mut">{{ $compare['scanned'] ? 'No clear competitor gap in the last scans.' : ($self ? 'No competitor scan is available for this business.' : 'Run a map scan on the Rankings screen to compare with competitors.') }}</p>@endforelse
            @foreach($compare['weak'] as $weak)<p>Weak to the {{ $weak['direction'] }} for “{{ $weak['keyword'] }}”: in the top three at {{ $weak['visible'] }} of {{ $weak['points'] }} points ({{ $weak['date'] }}).</p>@endforeach
            @if($compare['new'] !== [])<p>New competitors in the last 30 days: {{ implode(', ', $compare['new']) }}.</p>@endif
            @if($missingPhotos !== [])<p>No photo yet for: {{ implode(', ', $missingPhotos) }}.</p>@endif
            @if($attributes !== [])<p>Not filled in on Google (set these there if true): {{ implode(', ', array_slice($attributes, 0, 12)) }}.</p>@endif
            <p class="note">These are suggestions, not promises about ranking.</p>
        </div></div>
    </div>

    @if($compare['competitors'] !== [])
        <div class="card"><div class="ch"><h2>Competitors seen in map scans</h2></div><div class="scroll"><table>
            <thead><tr><th>Business</th><th>Main category</th><th class="num">Rating</th><th class="num">Reviews</th><th class="num">Top 3</th></tr></thead><tbody>
            @if($compare['own'])<tr><td><b>{{ $business->name }}</b> {{ $self ? '(you)' : '(this client)' }}</td><td>{{ $compare['own']['category'] ?? '—' }}</td><td class="num">{{ $compare['own']['rating'] ?? '—' }}</td><td class="num">{{ $compare['own']['reviews'] ?? '—' }}</td><td class="num">—</td></tr>@endif
            @foreach($compare['competitors'] as $c)
                <tr><td>{{ $c['name'] }}</td><td>{{ $c['category'] ?? '—' }}</td><td class="num">{{ $c['rating'] ?? '—' }}</td><td class="num">{{ $c['reviews'] ?? '—' }}</td><td class="num">{{ $c['points'] ? $c['top3'].'/'.$c['points'] : '—' }}</td></tr>
            @endforeach
        </tbody></table></div></div>
    @endif

    <div class="card"><div class="ch"><h2>Changes seen on Google</h2></div>
        @if($changes->isEmpty())
            <div class="empty">No change has been noticed between reads.</div>
        @else
            <div class="list">@foreach($changes as $change)
                <div class="pad" data-change="{{ $change->uid }}">
                    <div class="mgrow"><b class="sp">{{ \App\Library\GbpAutopilot\ProfileHistory::FIELDS[$change->field] ?? $change->field }}</b>
                        <span class="pill {{ $change->origin === 'external' ? 'a' : 'g' }}">{{ $change->origin === 'external' ? 'Changed on Google' : 'Changed by MotionGrove' }}</span>
                        <span class="mut sm">{{ $change->detected_at->format('M j') }}</span></div>
                    <div class="cmp"><div><small>Before</small>{{ \App\Library\GbpAutopilot\ProfileHistory::readable($change->field, $change->before['v'] ?? null) }}</div>
                        <div class="new"><small>After</small>{{ \App\Library\GbpAutopilot\ProfileHistory::readable($change->field, $change->after['v'] ?? null) }}</div></div>
                    @if($change->status === 'open')
                        <div class="mgrow" style="margin-top:8px">
                            @if(isset(\App\Library\GbpAutopilot\ProfileHistory::RESTORABLE[$change->field]))
                                <form method="POST" action="{{ $post('restore', [$change->uid]) }}">@csrf<button class="btn s">Prepare restoring the earlier value</button></form>
                            @endif
                            <form method="POST" action="{{ $post('acknowledge', [$change->uid]) }}">@csrf<button class="btn s q">It is correct</button></form>
                        </div>
                    @else
                        <p class="mut sm">{{ $change->status === 'restoring' ? 'Restore prepared; see Approvals.' : 'Checked.' }}</p>
                    @endif
                </div>
            @endforeach</div>
        @endif
        <div class="pad note">History is kept for {{ \App\Library\GbpAutopilot\ProfileHistory::days() }} days, the most Google allows. Nothing is reverted automatically.</div>
    </div>

    <div class="g2">
        <div class="card"><div class="ch"><h2>Request a profile change</h2></div><div class="pad">
            <p class="note">Each request is shown before and after in Approvals. Nothing is sent until it is approved there.</p>
            <details><summary>Opening hours</summary>
                <form method="POST" action="{{ $post('change') }}">@csrf<input type="hidden" name="field" value="hours">
                    <div class="mgrow">@foreach(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day)<label><input type="checkbox" class="cb" name="days[]" value="{{ $day }}"> {{ ucfirst(substr($day, 0, 3)) }}</label>@endforeach</div>
                    <div class="mgrow" style="margin-top:6px"><label>Opens <input class="in" type="time" name="open"></label><label>Closes <input class="in" type="time" name="close"></label><label><input type="checkbox" class="cb" name="closed" value="1"> Closed</label></div>
                    <button class="btn s p">Prepare</button></form>
            </details>
            <details><summary>Holiday or special hours</summary>
                <form method="POST" action="{{ $post('change') }}">@csrf<input type="hidden" name="field" value="special_hours">
                    <div class="mgrow"><label>Date <input class="in" type="date" name="date" required></label><label>Opens <input class="in" type="time" name="open"></label><label>Closes <input class="in" type="time" name="close"></label><label><input type="checkbox" class="cb" name="closed" value="1"> Closed</label></div>
                    <button class="btn s p">Prepare</button></form>
            </details>
            <details><summary>Description</summary>
                <form method="POST" action="{{ $post('change') }}">@csrf<input type="hidden" name="field" value="gbp_description">
                    <textarea class="in" name="value" rows="4" maxlength="750" style="width:100%" aria-label="Business description" required>{{ $audit['profile']['profile']['description'] ?? '' }}</textarea>
                    <button class="btn s p">Prepare</button></form>
            </details>
            <details><summary>Website or phone</summary>
                <form method="POST" action="{{ $post('change') }}" class="mgrow">@csrf<input type="hidden" name="field" value="websiteUri"><label>Website <input class="in" type="url" name="value" required value="{{ $audit['profile']['websiteUri'] ?? '' }}"></label><button class="btn s p">Prepare</button></form>
                <form method="POST" action="{{ $post('change') }}" class="mgrow" style="margin-top:6px">@csrf<input type="hidden" name="field" value="phone"><label>Phone <input class="in" type="tel" name="value" required value="{{ $audit['profile']['phoneNumbers']['primaryPhone'] ?? '' }}"></label><button class="btn s p">Prepare</button></form>
            </details>
            <details><summary>Categories</summary>
                <form method="POST" action="{{ $post('change') }}" class="mgrow">@csrf<input type="hidden" name="field" value="category"><label>Add a category <input class="in" name="value" maxlength="100" required></label><button class="btn s p">Prepare</button></form>
                <form method="POST" action="{{ $post('change') }}" style="margin-top:8px">@csrf<input type="hidden" name="field" value="primary_category">
                    <label>New primary category <input class="in" name="value" maxlength="100" required></label>
                    <label class="chk"><input type="checkbox" class="cb" name="confirmed" value="1" required><span class="sp">I understand changing the primary category can affect how the business is found and may make Google ask for re-verification.</span></label>
                    <button class="btn s p">Prepare</button></form>
                <p class="note">Use Google's exact category name. Add only what truly describes the business.</p>
            </details>
            <details><summary>Booking link</summary>
                <form method="POST" action="{{ $post('change') }}" class="mgrow">@csrf<input type="hidden" name="field" value="appointment"><label>Booking page <input class="in" type="url" name="value" required></label><button class="btn s p">Prepare</button></form>
            </details>
            @if(! empty($audit['attributes']['available']))
                <details><summary>Business attributes</summary>
                    <form method="POST" action="{{ $post('change') }}">@csrf<input type="hidden" name="field" value="attributes">
                        @foreach(array_slice($audit['attributes']['available'], 0, 40) as $attribute)
                            @php $now = $audit['attributes']['values'][$attribute['name']] ?? null; @endphp
                            <label style="display:block">{{ $attribute['label'] }} <select class="in" name="attributes[{{ $attribute['name'] }}]">
                                <option value="">Leave {{ $now === null ? '(not set)' : ($now ? '(yes)' : '(no)') }}</option><option value="1">Yes</option><option value="0">No</option></select></label>
                        @endforeach
                        <button class="btn s p">Prepare</button></form>
                </details>
            @endif
            @if(! empty($audit['profile']['serviceArea']))
                <details><summary>Service area</summary>
                    <form method="POST" action="{{ $post('change') }}">@csrf<input type="hidden" name="field" value="service_area">
                        <p class="note">This replaces the whole list (up to 20). Each area needs its <a href="https://developers.google.com/maps/documentation/places/web-service/place-id" target="_blank" rel="noopener">Google Place ID</a>.</p>
                        @php $areas = array_values($audit['profile']['serviceArea']['places']['placeInfos'] ?? []); @endphp
                        @for($i = 0; $i < min(20, count($areas) + 3); $i++)
                            <div class="mgrow" style="margin-top:4px"><label>Area <input class="in" name="places[{{ $i }}][name]" value="{{ $areas[$i]['placeName'] ?? '' }}"></label>
                                <label>Place ID <input class="in" name="places[{{ $i }}][place_id]" value="{{ $areas[$i]['placeId'] ?? '' }}"></label></div>
                        @endfor
                        <button class="btn s p">Prepare</button></form>
                </details>
            @endif
        </div></div>

        <form method="POST" action="{{ $post('offer') }}" class="card">@csrf
            <div class="ch"><h2>Offer or event post</h2></div>
            <div class="pad">
                <p class="note">{{ $self ? 'Only offers and events that are real.' : 'Only real offers and events the business gave you.' }}</p>
                <div class="mgrow"><label>Type <select class="in" name="topic">@foreach(\App\Library\GbpAutopilot\OfferPosts::TOPICS as $key => $label)<option value="{{ $key }}" @selected(old('topic') === $key)>{{ $label }}</option>@endforeach</select></label>
                    <label>Title <input class="in" name="title" maxlength="58" required value="{{ old('title') }}"></label></div>
                <label style="display:block;margin-top:6px">Text <textarea class="in" name="body" rows="3" maxlength="1500" required style="width:100%">{{ old('body') }}</textarea></label>
                <div class="mgrow" style="margin-top:6px"><label>Starts <input class="in" type="date" name="start" required value="{{ old('start') }}"></label><label>Ends <input class="in" type="date" name="end" required value="{{ old('end') }}"></label></div>
                <div class="mgrow" style="margin-top:6px"><label>Coupon code <input class="in" name="coupon" maxlength="58" value="{{ old('coupon') }}"></label><label>Terms <input class="in" name="terms" maxlength="500" value="{{ old('terms') }}"></label></div>
                <div style="margin-top:10px"><button class="btn p">Send to approvals</button></div>
            </div>
        </form>
    </div>

    <div class="card" data-section="guided"><div class="ch"><h2>Done on Google, not by MotionGrove</h2></div>
        <div class="list">
            @foreach($guided as $step)
                <div class="chk"><span class="sp"><b>{{ $step['title'] }}</b><br><span class="mut sm">{{ $step['detail'] }}</span></span>
                    <a class="btn s q" href="{{ $step['url'] }}" target="_blank" rel="noopener">Open</a></div>
            @endforeach
        </div>
    </div>

    <div class="card"><div class="ch"><h2>Photos and media rights</h2></div>
        @if($photos->isEmpty())
            <div class="empty">Photos published on this business's website appear here.</div>
        @else
            <div class="list">@foreach($photos as $photo)
                <form method="POST" action="{{ $post('media') }}" class="chk" style="flex-wrap:wrap">@csrf<input type="hidden" name="asset" value="{{ $photo->id }}">
                    <img src="{{ $photo->url() }}" alt="" width="56" height="56" loading="lazy" style="object-fit:cover;border-radius:8px">
                    <span class="sp" style="min-width:180px">{{ $photo->alt_text ?: 'Website photo' }}<br><span class="mut sm">{{ ['approved' => 'Approved for Google', 'excluded' => 'Not to be used'][$media[$photo->id]->decision ?? ''] ?? 'Not decided: waits for approval each time' }}</span></span>
                    <select class="in" name="category" aria-label="Photo type">@foreach(\App\Library\GbpAutopilot\MediaRights::CATEGORIES as $key => $label)<option value="{{ $key }}" @selected(($media[$photo->id]->category ?? 'ADDITIONAL') === $key)>{{ $label }}</option>@endforeach</select>
                    <button class="btn s" name="decision" value="approved">The business may use it</button>
                    <button class="btn s q" name="decision" value="excluded">Do not use</button>
                </form>
            @endforeach</div>
        @endif
    </div>

    <div class="card"><div class="ch"><h2>Recent publishing</h2></div>
        @if($items->isEmpty())
            <div class="empty">Nothing has been approved or sent yet.</div>
        @else
            <div class="list">@foreach($items as $item)
                <div class="chk"><span class="pill {{ ['published' => 'g', 'failed' => 'r'][$item->status] ?? 'b' }}">{{ ucfirst($item->status) }}</span>
                    <span class="sp">{{ \Illuminate\Support\Str::limit($item->body ?: 'Photo', 100) }}
                        @if($item->failure_reason)<br><span class="mut sm">{{ str_replace('_', ' ', $item->failure_reason) }}</span>@endif
                        @if($item->reply_state === 'PENDING')<br><span class="mut sm">Google is reviewing this reply</span>@endif</span>
                    <span class="mut sm">{{ $item->updated_at?->diffForHumans() }}</span></div>
            @endforeach</div>
        @endif
    </div>
