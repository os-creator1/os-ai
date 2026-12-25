@php
    $action = fn (string $name, array $extra = []) => route('customer.guided-setup.'.$name, ['session' => $setup->uid] + $extra);
    $lastMessage = $messages->last();
@endphp
<div data-working="{{ $working ? 1 : 0 }}">
    @if(($problem ?? null) || $errors->any())
        <div class="alert alert-danger p-1" role="alert">
            {{ $problem ?? '' }}
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <div class="d-flex align-items-center gap-1 mb-1">
        <div class="progress flex-grow-1" style="height: .5rem" role="progressbar" aria-label="Setup progress" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar" style="width: {{ $percent }}%"></div>
        </div>
        <small class="text-muted">{{ $percent }}%</small>
        <a class="small text-nowrap" href="{{ route('user.home') }}">Finish later</a>
    </div>

    @include('customer.guided-setup._overview')

    <div class="row">
        <div class="col-lg-5 order-lg-1">
            {{-- Conversation --}}
            <div class="card">
                <div class="card-body">
                    <div class="gs-chat mb-1" data-chat aria-live="polite">
                        @foreach($messages as $message)
                            <div class="d-flex mb-1 {{ $message->role === 'user' ? 'justify-content-end' : '' }}">
                                <div class="gs-bubble rounded p-1 {{ $message->role === 'user' ? 'bg-primary text-white' : 'border' }}"><span class="gs-text">{{ $message->body }}</span>
                                    @if($message->kind === 'connection' && ($card = $connections->get($message->payload['connection'] ?? '')) && $card['url'] && $card['status'] !== 'connected')
                                        <form class="mt-50" method="POST" action="{{ $action('connections.start', ['connection' => $card['key']]) }}">@csrf<button class="btn btn-sm btn-primary">Connect {{ $card['title'] }}</button></form>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                        @if($working)
                            <div class="text-muted small"><span class="spinner-border spinner-border-sm" role="status"></span> Reading what you shared…</div>
                        @endif
                    </div>

                    @if($question)
                        <div class="border rounded p-1 mb-1" id="gs-question" data-question="{{ $question['key'] }}">
                            <div class="fw-bolder">{{ $question['prompt'] }}</div>
                            @if($question['hint'])<div class="text-muted small mb-50">{{ $question['hint'] }}</div>@endif

                            @if($question['kind'] === 'locale')
                                <form method="POST" action="{{ $action('answer') }}" data-setup-form class="row g-50">
                                    @csrf
                                    <input type="hidden" name="key" value="locale">
                                    <div class="col-12">
                                        <label class="form-label" for="gs-mode">How do you work?</label>
                                        <select class="form-select" id="gs-mode" name="service_mode">
                                            <option value="service_area">I travel to customers</option>
                                            <option value="storefront">Customers come to me</option>
                                            <option value="hybrid">Both</option>
                                            <option value="online">Online only</option>
                                        </select>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label" for="gs-country">Country</label>
                                        <select class="form-select" id="gs-country" name="country_code" required>
                                            <option value="">Choose…</option>
                                            @foreach($locale['countries'] as $code => $label)<option value="{{ $code }}" @selected($code === ($business?->country_code ?? $guess['country']))>{{ $label }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label" for="gs-currency">Currency</label>
                                        <select class="form-select" id="gs-currency" name="currency_code" required>
                                            <option value="">Choose…</option>
                                            @foreach($locale['currencies'] as $code => $label)<option value="{{ $code }}" @selected($code === ($business?->currency_code ?? $guess['currency']))>{{ $label }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="gs-timezone">Timezone</label>
                                        <select class="form-select" id="gs-timezone" name="timezone" required data-guess-timezone>
                                            <option value="">Choose…</option>
                                            @foreach($locale['timezones'] as $code => $label)<option value="{{ $code }}" @selected($code === ($business?->timezone))>{{ $label }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="col-sm-6"><label class="form-label" for="gs-city">Main city</label><input class="form-control" id="gs-city" name="city" maxlength="120" value="{{ $cards->get('location.city')?->first()?->value['text'] ?? $cards->get('area')?->first()?->value['text'] ?? '' }}"></div>
                                    <div class="col-sm-6"><label class="form-label" for="gs-region">State / region</label><input class="form-control" id="gs-region" name="region" maxlength="120" value="{{ ($cards->get('location.region')?->first()?->value['text']) ?? '' }}"></div>
                                    <div class="col-12"><label class="form-label" for="gs-address">Street address (only if customers visit)</label><input class="form-control" id="gs-address" name="address_line_1" maxlength="190" value="{{ ($cards->get('location.address')?->first()?->value['text']) ?? '' }}"></div>
                                    @if($locale['currencies'] === [])
                                        <div class="col-12"><div class="alert alert-warning p-1 mb-0" role="alert">No currency is available on this system yet, so this step can't be saved. Please contact support. Everything you've entered so far is kept.</div></div>
                                    @endif
                                    <div class="col-12"><button class="btn btn-primary btn-sm" @disabled($locale['currencies'] === [])>Save</button></div>
                                </form>
                            @elseif($question['kind'] === 'choice')
                                <div class="d-flex flex-wrap gap-50">
                                    @foreach($question['options'] as $value => $label)
                                        <form method="POST" action="{{ $action('answer') }}" data-setup-form>
                                            @csrf
                                            <input type="hidden" name="key" value="{{ $question['key'] }}">
                                            <input type="hidden" name="value" value="{{ $value }}">
                                            <button class="btn btn-sm btn-outline-primary">{{ $label }}</button>
                                        </form>
                                    @endforeach
                                </div>
                            @elseif($question['kind'] === 'yesno')
                                <div class="d-flex gap-50">
                                    @foreach(['yes' => 'Yes', 'no' => 'No'] as $value => $label)
                                        <form method="POST" action="{{ $action('answer') }}" data-setup-form>
                                            @csrf
                                            <input type="hidden" name="key" value="{{ $question['key'] }}">
                                            <input type="hidden" name="value" value="{{ $value }}">
                                            <button class="btn btn-sm btn-outline-primary">{{ $label }}</button>
                                        </form>
                                    @endforeach
                                </div>
                            @endif

                            <form method="POST" action="{{ $action('skip') }}" data-setup-form>
                                @csrf
                                <input type="hidden" name="key" value="{{ $question['key'] }}">
                                <button class="btn btn-link btn-sm px-0">Skip for now</button>
                            </form>
                        </div>
                    @endif

                    <form method="POST" action="{{ $action('message') }}" data-setup-form data-chat-form class="d-flex gap-50">
                        @csrf
                        <input type="hidden" name="client_message_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <label class="visually-hidden" for="gs-text">Your answer</label>
                        <input class="form-control" id="gs-text" name="text" maxlength="4000" required autocomplete="off" placeholder="{{ $setup->website_url ? 'Type your answer…' : 'yourwebsite.com, or describe your business' }}">
                        <button class="btn btn-primary text-nowrap flex-shrink-0">Send</button>
                    </form>
                    <small class="text-muted">Never type passwords or card numbers here.</small>
                </div>
            </div>

            {{-- What to read --}}
            <div class="card" id="gs-share">
                <div class="card-body">
                    <h4 class="card-title">Share what you have</h4>
                    <form method="POST" action="{{ $action('website') }}" data-setup-form class="d-flex gap-50 mb-1">
                        @csrf
                        <label class="visually-hidden" for="gs-url">Website address</label>
                        <input class="form-control" id="gs-url" name="url" value="{{ $setup->website_url }}" placeholder="yourwebsite.com" required>
                        <button class="btn btn-outline-primary text-nowrap flex-shrink-0">Read website</button>
                    </form>
                    <form method="POST" action="{{ $action('files') }}" data-setup-form enctype="multipart/form-data">
                        @csrf
                        <label class="form-label" for="gs-file">{{ $ocr ? 'Price list, brochure, menu, screenshot or photo' : 'Price list, brochure, packages or CSV (txt, csv, docx, pdf)' }}</label>
                        <div class="d-flex flex-wrap gap-50">
                            <input class="form-control flex-grow-1 w-auto" type="file" id="gs-file" name="file" accept=".txt,.md,.csv,.docx,.pdf{{ $ocr ? ',.png,.jpg,.jpeg,.webp' : '' }}">
                            <select class="form-select w-auto" name="kind" aria-label="Kind of file">
                                <option value="price_list">Price list / packages</option>
                                <option value="document">Brochure or other</option>
                            </select>
                        </div>
                        <label class="form-label mt-50" for="gs-description">…or describe your business</label>
                        <textarea class="form-control" id="gs-description" name="description" rows="2" maxlength="20000"></textarea>
                        <button class="btn btn-outline-primary btn-sm mt-50">Add</button>
                    </form>
                    @if($ocr)<p class="small text-muted mb-0 mt-50">Photos and scans are read on our own server. Check every price it reads.</p>@endif
                    @if($aiAllowance)
                        <form method="POST" action="{{ $action('ai-reading') }}" class="border rounded p-1 mt-1" data-role="ai-reading">
                            @csrf
                            <label class="d-flex gap-50 mb-50"><input type="checkbox" class="form-check-input" name="allow" value="1" @checked($setup->ai_reading_opt_in) @disabled(! $aiAllowance->usable())>
                                <span>Also use AI to read what I share</span></label>
                            <span class="d-block small text-muted mb-50">Uses your plan's AI allowance, one small request for each thing you share. It can only quote what's written there.
                                {{ $aiAllowance->usable() ? ($aiAllowance->status === 'nearing_limit' ? 'Your allowance is nearly used up.' : '') : 'You have no AI allowance left to use right now.' }}</span>
                            <button class="btn btn-sm btn-outline-secondary">Save</button>
                        </form>
                    @endif
                    @if($business)
                        <div class="mt-1">
                            @if(($connections['google_profile']['status'] ?? '') === 'connected')
                                <form method="POST" action="{{ $action('google-profile') }}" data-setup-form>@csrf<button class="btn btn-outline-primary btn-sm">Read my Google Business Profile</button></form>
                            @elseif($connections['google_profile']['url'] ?? null)
                                <a href="#gs-connections">Connect Google Business Profile</a>
                            @endif
                        </div>
                    @endif
                    @if($sources->isNotEmpty())
                        <ul class="list-unstyled mt-1 mb-0">
                            @foreach($sources as $source)
                                <li class="d-flex justify-content-between gap-1 border-top py-50 gs-card">
                                    <span>{{ $source->label }}
                                        @if(($source->meta['kind'] ?? null) === 'contacts')
                                            <span class="d-block small text-muted">This looks like a contact list. Bring contacts in with Contacts → Import; we don't import them here.</span>
                                        @endif
                                    </span>
                                    @if($source->status === 'failed' || in_array($source->id, $staleSources, true))
                                        <form method="POST" action="{{ $action('retry', ['source' => $source->uid]) }}" data-setup-form>@csrf<button class="btn btn-sm btn-outline-danger">Couldn't read · Retry</button></form>
                                    @else
                                        <span class="badge bg-light-{{ $source->status === 'ready' ? 'success' : 'secondary' }}">{{ $source->status === 'ready' ? 'Read' : 'Reading' }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-lg-7 order-lg-0">
            @if($checklist)
                @include('customer.guided-setup._checklist')
            @endif

            <div id="gs-cards">
            @include('customer.guided-setup._cards')
            </div>

            @if($business)
                @include('customer.guided-setup._branding')
                @include('customer.guided-setup._payments')
                @include('customer.guided-setup._connections')
            @endif

            @if($setup->agency_workspace_id !== null && ! $business)
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title">Client draft</h4>
                        <p class="mb-1">Confirm or correct the cards above. Then set up the client's account from your client setup page.</p>
                        @php $agencyUid = \App\Models\Workspace::query()->whereKey($setup->agency_workspace_id)->value('uid'); @endphp
                        <a class="btn btn-primary" href="{{ route('customer.guided-setup.agency.index', ['workspaceUid' => $agencyUid]) }}">Go to client setup</a>
                    </div>
                </div>
            @else
            <div class="card">
                <div class="card-body">
                    <h4 class="card-title">{{ $setup->configured_at ? 'Update your account' : 'Build my account' }}</h4>
                    <p class="text-muted mb-1">Prepares your profile, packages, pipeline, forms, booking, message templates, follow-up drafts and a contract draft{{ $playbook ? ' for a '.lcfirst($playbook->label) : '' }}. It only adds what is missing. Nothing is sent, published or charged.</p>
                    <form method="POST" action="{{ $action('build') }}" data-setup-form>
                        @csrf
                        <button class="btn btn-primary" @disabled($working)>{{ $setup->configured_at ? 'Add anything missing' : 'Build my account' }}</button>
                    </form>
                    <p class="small text-muted mt-50 mb-0">Only cards you have confirmed or edited are used.</p>
                    @if(! $setup->configured_at)
                        <form method="POST" action="{{ $action('abandon') }}" class="mt-50">@csrf<button class="btn btn-link btn-sm px-0 text-muted">Start over</button></form>
                    @endif
                </div>
            </div>
            @endif
        </div>
    </div>
</div>
