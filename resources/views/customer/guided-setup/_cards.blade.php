@php
    $titles = [
        'business.name' => 'Business name', 'business.description' => 'Description', 'business.email' => 'Email', 'business.phone' => 'Phone',
        'location.address' => 'Street address', 'location.city' => 'City', 'location.region' => 'State / region', 'location.postal' => 'Postal code', 'location.country' => 'Country',
        'package' => 'Packages and prices', 'service' => 'Services', 'area' => 'Service areas', 'hours' => 'Opening hours', 'faq' => 'Questions customers ask',
        'policy.deposit' => 'Deposit', 'policy.cancellation' => 'Cancellation terms', 'booking.process' => 'How booking works',
        'social.facebook' => 'Facebook', 'social.instagram' => 'Instagram', 'social.google' => 'Google listing', 'brand.logo' => 'Logo', 'brand.color' => 'Brand colours',
    ];
    $current = $business ? [
        'business.name' => $business->name, 'business.email' => $business->email, 'business.phone' => $business->phone, 'business.description' => $business->description,
        'social.facebook' => $business->facebook_url, 'social.instagram' => $business->instagram_url, 'social.google' => $business->google_business_profile_url,
    ] : [];
    $confidence = ['high' => ['success', 'Found clearly'], 'medium' => ['info', 'Likely'], 'low' => ['warning', 'Please check']];
    $unconfirmed = $cards->flatten(1)->where('status', 'suggested')->where('confidence', '!=', 'low')->count();
@endphp

@if($cards->except('site.page')->isNotEmpty())
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
        <h3 class="h4 mb-0">What we found</h3>
        @if($unconfirmed > 0)
            <form method="POST" action="{{ route('customer.guided-setup.confirm-all', ['session' => $setup->uid]) }}" data-setup-form>
                @csrf<button class="btn btn-success btn-sm">These look right ({{ $unconfirmed }})</button>
            </form>
        @endif
    </div>
@endif

@foreach($titles as $field => $title)
    @continue(! $cards->has($field))
    <div class="card mb-1">
        <div class="card-body p-1">
            <h5 class="mb-50">{{ $title }}</h5>
            @foreach($cards[$field] as $card)
                @php
                    $v = $card->value;
                    $url = route('customer.guided-setup.suggestion', ['session' => $setup->uid, 'suggestion' => $card->uid]);
                    $done = $card->status !== 'suggested';
                    $differs = filled($current[$field] ?? null) && ($current[$field] !== ($v['text'] ?? null));
                @endphp
                <div class="border-top py-50 gs-card" id="gs-s-{{ $card->uid }}">
                    <div class="d-flex flex-wrap justify-content-between gap-50">
                        <div>
                            @switch($field)
                                @case('package')
                                    <strong>{{ $v['name'] }}</strong>
                                    @if(isset($v['price_minor'])) — {{ ! empty($v['from']) ? 'from ' : '' }}{{ $v['symbol'] ?? '' }}{{ number_format($v['price_minor'] / 100, 2) }} @endif
                                    @if(! empty($v['description']))<div class="small text-muted">{{ $v['description'] }}</div>@endif
                                    @break
                                @case('service') {{ $v['name'] }} @break
                                @case('faq') <strong>{{ $v['question'] }}</strong><div class="small">{{ $v['answer'] }}</div> @break
                                @case('hours') {{ ucfirst($card->item_key) }}: {{ isset($v['closed']) ? 'Closed' : $v['open'].' – '.$v['close'] }} @break
                                @case('brand.color') <span class="gs-swatch" style="background: {{ preg_match('/^#[0-9a-f]{3,8}$/i', $v['text']) ? $v['text'] : 'transparent' }}"></span> {{ $v['text'] }} @break
                                @case('brand.logo') <a href="{{ $v['text'] }}" target="_blank" rel="noopener noreferrer nofollow">View the logo we found</a> @break
                                @default {{ $v['text'] ?? '' }}
                            @endswitch
                            <div class="small text-muted" title="{{ $card->evidence }}">
                                @if($done)
                                    <span class="badge bg-light-success">{{ $card->status === 'edited' ? 'Your version' : 'Confirmed' }}</span>
                                @else
                                    <span class="badge bg-light-{{ $confidence[$card->confidence][0] ?? 'secondary' }}">{{ $confidence[$card->confidence][1] ?? $card->confidence }}</span>
                                @endif
                                {{ \Illuminate\Support\Str::limit($card->evidence, 110) }}
                            </div>
                            @if($differs)<div class="small text-warning">Your account currently says: {{ $current[$field] }}. It stays unless you choose to replace it.</div>@endif
                        </div>
                        <div class="d-flex align-items-start gap-50">
                            @unless($done)
                                <form method="POST" action="{{ $url }}" data-setup-form class="d-flex align-items-center gap-50">
                                    @csrf
                                    <input type="hidden" name="action" value="confirm">
                                    @if($differs)<label class="small"><input type="checkbox" name="replace" value="1"> Replace</label>@endif
                                    <button class="btn btn-sm btn-outline-success">Yes</button>
                                </form>
                            @endunless
                            <form method="POST" action="{{ $url }}" data-setup-form>
                                @csrf<input type="hidden" name="action" value="reject">
                                <button class="btn btn-sm btn-outline-secondary">Remove</button>
                            </form>
                        </div>
                    </div>
                    @if(! in_array($field, ['brand.color', 'brand.logo'], true))
                        <details data-keep="{{ $card->uid }}">
                            <summary class="small">Edit</summary>
                            <form method="POST" action="{{ $url }}" data-setup-form class="row g-50 mt-25">
                                @csrf<input type="hidden" name="action" value="edit">
                                @if($field === 'package')
                                    <div class="col-sm-7"><input class="form-control form-control-sm" name="name" value="{{ $v['name'] }}" aria-label="Name" required></div>
                                    <div class="col-sm-5"><input class="form-control form-control-sm" name="price" type="number" step="0.01" min="0" value="{{ isset($v['price_minor']) ? $v['price_minor'] / 100 : '' }}" aria-label="Price" placeholder="Price"></div>
                                    <div class="col-12"><textarea class="form-control form-control-sm" name="description" rows="2" aria-label="What's included">{{ $v['description'] ?? '' }}</textarea></div>
                                @elseif($field === 'service')
                                    <div class="col-12"><input class="form-control form-control-sm" name="name" value="{{ $v['name'] }}" aria-label="Service" required></div>
                                @elseif($field === 'faq')
                                    <div class="col-12"><input class="form-control form-control-sm" name="question" value="{{ $v['question'] }}" aria-label="Question" required></div>
                                    <div class="col-12"><textarea class="form-control form-control-sm" name="answer" rows="2" aria-label="Answer" required>{{ $v['answer'] }}</textarea></div>
                                @elseif($field === 'hours')
                                    <div class="col-4"><input class="form-control form-control-sm" type="time" name="open" value="{{ $v['open'] ?? '' }}" aria-label="Opens"></div>
                                    <div class="col-4"><input class="form-control form-control-sm" type="time" name="close" value="{{ $v['close'] ?? '' }}" aria-label="Closes"></div>
                                    <div class="col-4"><label class="small"><input type="checkbox" name="closed" value="1" @checked(isset($v['closed']))> Closed</label></div>
                                @else
                                    <div class="col-12"><textarea class="form-control form-control-sm" name="text" rows="{{ mb_strlen($v['text'] ?? '') > 80 ? 3 : 1 }}" aria-label="{{ $title }}" required>{{ $v['text'] ?? '' }}</textarea></div>
                                @endif
                                @if($differs)<div class="col-12"><label class="small"><input type="checkbox" name="replace" value="1" checked> Replace what my account says</label></div>@endif
                                <div class="col-12"><button class="btn btn-sm btn-primary">Save</button></div>
                            </form>
                        </details>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endforeach

@if($cards->has('site.page'))
    <div class="card mb-1">
        <div class="card-body p-1">
            <details data-keep="site">
                <summary><strong>Your current website's pages</strong> ({{ $cards['site.page']->count() }})</summary>
                <ul class="mt-50 mb-0">
                    @foreach($cards['site.page'] as $page)
                        <li class="gs-card"><a href="{{ $page->value['url'] }}" target="_blank" rel="noopener noreferrer nofollow">{{ $page->value['title'] }}</a></li>
                    @endforeach
                </ul>
            </details>
        </div>
    </div>
@endif
