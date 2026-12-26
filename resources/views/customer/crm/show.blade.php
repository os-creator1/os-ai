@extends('layouts/contentLayoutMaster')

{{--
    One CRM deal. Layout and behaviour follow the approved "Opportunity detail" design:
    header with contact actions and Won/Lost, a segmented stage selector, a Next step card,
    inline-editable Details ("saves as you go"), the originating form submission and the
    Activity timeline. Every control is backed by a real route; each mutation is re-authorised
    server-side (CrmOpportunitiesController). All styling is scoped under `.od`.
--}}

@section('title', $opportunity->title)

@section('page-style')
    {{-- The design's typeface, loaded the same way the CRM board and Catalog pages load it. --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/crm/opportunity-detail.css') }}?v=2">
@endsection

@section('content')
    @php
        $workspaceUid = request()->route('workspaceUid');
        $businessUid = request()->route('businessUid');
        $routeArgs = [$workspaceUid, $businessUid, $opportunity->uid];
        $Status = \App\Enums\Crm\CrmOpportunityStatus::class;
        $ContactStatus = \App\Enums\Crm\CrmContactStatus::class;
        $isOpen = $opportunity->isOpen();
        $links = $detail['links'];
        $strip = $detail['stageStrip'];
        $statusTone = ['open' => 'bl', 'won' => 'g', 'lost' => 'nn'][$opportunity->status->value] ?? 'nn';
        $contactTone = $opportunity->contact_status === $ContactStatus::InContact ? 'g' : 'a';
        $contactLabel = $opportunity->contact_status === $ContactStatus::InContact ? 'In contact' : 'No contact yet';
        $form = $detail['form'];
        $editable = $canManage;
        $fieldsEditable = $canManage && $isOpen;
        $contact = $detail['contact'];
        $svg = fn (string $d, int $s = 16) => '<svg class="od-ic" viewBox="0 0 24 24" width="'.$s.'" height="'.$s.'" aria-hidden="true">'.$d.'</svg>';
    @endphp

    <section id="crm-opportunity" class="od" data-role="crm-opportunity"
             data-config="{{ json_encode([
                 'fieldUrl' => route('customer.workspaces.businesses.crm.opportunities.field', $routeArgs),
                 'moveUrl' => route('customer.workspaces.businesses.crm.opportunities.move', $routeArgs),
                 'noteUrl' => route('customer.workspaces.businesses.crm.opportunities.notes.store', $routeArgs),
                 'packagesUrl' => route('customer.workspaces.businesses.crm.opportunities.packages', $routeArgs),
                 'csrf' => csrf_token(),
                 'stage' => $stage->uid,
                 'open' => $isOpen,
             ]) }}">
        <a class="od-back" href="{{ route('customer.workspaces.businesses.crm.board', [$workspaceUid, $businessUid, 'pipeline' => $pipeline->uid]) }}">{!! $svg('<path d="M19 12H5M11 6l-6 6 6 6"/>', 14) !!}{{ $pipeline->name }}</a>

        <div class="od-live" role="status" aria-live="polite" data-role="od-status"></div>

        <div class="od-head">
            <span class="od-avatar" aria-hidden="true">{{ $detail['initials'] }}</span>
            <div class="od-who">
                <div class="od-name-row">
                    <h1 data-role="crm-opportunity-title">
                        @if ($links['profile'])
                            <a href="{{ $links['profile'] }}" data-role="crm-opportunity-contact">{{ $detail['name'] }}</a>
                        @else
                            {{ $detail['name'] }}
                        @endif
                    </h1>
                    <span class="od-pl {{ $statusTone }}" data-role="crm-opportunity-status">{{ $opportunity->status->label() }}</span>
                    <span class="od-pl {{ $contactTone }}" data-role="crm-opportunity-contact-status" data-od-contact-pill>{{ $contactLabel }}</span>
                    @if ($contact === null)<span class="od-pl nn">Contact removed</span>@endif
                </div>
                <div class="od-sub">
                    {!! $svg('<rect x="5" y="3.5" width="14" height="17" rx="2"/><path d="M9 8.5h6M9 12.5h6M9 16.5h3"/>', 15) !!}
                    <span data-od-title-text>{{ $opportunity->title }}</span>
                    @if ($form)<span> · {{ $form['title'] }}</span>@endif
                    @if ($opportunity->status === $Status::Lost && $opportunity->lost_reason)<span> · Lost because {{ $opportunity->lost_reason }}</span>@endif
                    @if ($editable)
                        <button type="button" class="od-link-ic" aria-label="Rename opportunity" data-od-rename>{!! $svg('<path d="M4 20h4L19 9l-4-4L4 16z"/>', 14) !!}</button>
                        <input class="od-rename" type="text" maxlength="150" value="{{ $opportunity->title }}" aria-label="Opportunity name" hidden data-od-rename-input>
                    @endif
                </div>
            </div>
            <div class="od-actions">
                @if ($links['profile'])
                    @if ($links['browserCalling'] && $contact['phone'])
                        <button type="button" class="od-ib" aria-label="Call {{ $detail['name'] }}" title="Call" data-role="contact-call" data-call-uid="{{ $contact['uid'] }}" data-call-label="{{ $detail['name'] }}" data-call-phone="{{ \App\Library\Contacts\ContactPhone::pretty($contact['phone']) }}" data-call-initials="{{ $detail['initials'] }}">{!! $svg('<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a1 1 0 0 1-1 1A16 16 0 0 1 4 5a1 1 0 0 1 1-1z"/>', 18) !!}</button>
                    @elseif ($links['tel'])
                        <a class="od-ib" href="{{ $links['tel'] }}" aria-label="Call {{ $detail['name'] }}" title="Call">{!! $svg('<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a1 1 0 0 1-1 1A16 16 0 0 1 4 5a1 1 0 0 1 1-1z"/>', 18) !!}</a>
                    @endif
                    @if ($links['text'])
                        <a class="od-ib" href="{{ $links['text'] }}" aria-label="Text {{ $detail['name'] }}" title="Text" data-role="opp-text">{!! $svg('<path d="M4 5h16v11H9l-5 4z"/>', 18) !!}</a>
                    @endif
                    @if ($links['email'])
                        <a class="od-ib" href="{{ $links['email'] }}" aria-label="Email {{ $detail['name'] }}" title="{{ $links['emailTitle'] ?? 'Email' }}" data-role="opp-email">{!! $svg('<rect x="3.5" y="5.5" width="17" height="13" rx="2"/><path d="M4 7l8 6 8-6"/>', 18) !!}</a>
                    @endif
                    @if ($editable)<span class="od-sep"></span>@endif
                @endif
                @if ($editable)
                    @if ($isOpen)
                        <details class="od-lost" data-role="crm-lost">
                            <summary class="od-btn od-b2">{!! $svg('<path d="M6 6l12 12M18 6L6 18"/>', 15) !!}Lost</summary>
                            <form method="POST" action="{{ route('customer.workspaces.businesses.crm.opportunities.lost', $routeArgs) }}" class="od-pop">
                                @csrf
                                <label for="crm-lost-reason">Reason (optional)</label>
                                <input id="crm-lost-reason" name="lost_reason" maxlength="255" autocomplete="off">
                                <button type="submit" class="od-btn od-b1">Mark lost</button>
                            </form>
                        </details>
                        <form method="POST" action="{{ route('customer.workspaces.businesses.crm.opportunities.won', $routeArgs) }}" data-od-once>
                            @csrf
                            <button type="submit" class="od-btn od-b1">{!! $svg('<path d="M8 4h8v5a4 4 0 0 1-8 0zM8 6H5a3 3 0 0 0 3 4M16 6h3a3 3 0 0 1-3 4M12 13v4M8.5 20h7M10 17h4"/>', 16) !!}Won</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('customer.workspaces.businesses.crm.opportunities.reopen', $routeArgs) }}" data-od-once>
                            @csrf
                            <button type="submit" class="od-btn od-b2">{!! $svg('<path d="M4 12a8 8 0 1 0 3-6.2M4 4v4h4"/>', 15) !!}Reopen</button>
                        </form>
                    @endif
                @endif
            </div>
        </div>

        <div class="od-stp" role="group" aria-label="Stage" data-role="crm-opportunity-stage" data-od-stages @if(! $isOpen) data-closed @endif>
            @if ($strip['archivedCurrent'])
                <button type="button" class="on" disabled data-stage="{{ $stage->uid }}">{{ $stage->name }} (archived)@if($strip['durationLabel'])<small>{{ $strip['durationLabel'] }}</small>@endif</button>
            @endif
            @foreach ($strip['stages'] as $option)
                @php $current = ! $strip['archivedCurrent'] && $option->is($stage); @endphp
                <button type="button" class="{{ $current ? 'on' : '' }}" data-stage="{{ $option->uid }}" data-name="{{ $option->name }}"
                        @if ($current) aria-current="step" @endif
                        @disabled(! $editable || ! $isOpen)
                        @if ($editable && $isOpen && ! $current) title="Move to {{ $option->name }}" @endif>
                    {{ $option->name }}
                    @if ($current && $strip['durationLabel'])<small data-od-duration>{{ $strip['durationLabel'] }}</small>@elseif ($editable && $isOpen)<small class="od-move" aria-hidden="true">Click to move</small>@endif
                </button>
            @endforeach
        </div>
        @if (! $isOpen)<p class="od-muted">This opportunity is {{ strtolower($opportunity->status->label()) }}. Reopen it to move it between stages.</p>@endif

        <div class="od-grid">
            <div class="od-col">
                <section class="od-card od-pad" data-role="od-next">
                    <div class="od-row"><b class="od-h">Next step</b><span class="od-pl {{ $detail['nextStep']['tone'] }}">{{ $detail['nextStep']['badge'] }}</span></div>
                    <div class="od-qas">
                        @if ($links['textSnippets'])
                            <a href="{{ $links['textSnippets'] }}" class="od-qa" data-role="opp-snippet"><span class="od-qi" style="background:#E4EEF6;color:#1F5682">{!! $svg('<path d="M5 4h10l4 4v12H5zM9 12h6M9 16h4"/>') !!}</span>Text a snippet</a>
                        @endif
                        @if ($links['quote'])
                            <form method="POST" action="{{ $links['quote'] }}" class="od-qaf" data-od-once data-od-await-saves>
                                @csrf
                                <input type="hidden" name="kind" value="proposal">
                                <input type="hidden" name="via" value="editor">
                                <input type="hidden" name="contact_uid" value="{{ $contact['uid'] }}">
                                <input type="hidden" name="opportunity_uid" value="{{ $opportunity->uid }}">
                                <input type="hidden" name="prefill" value="opportunity">
                                <input type="hidden" name="title" value="{{ \Illuminate\Support\Str::limit('Proposal for '.$detail['name'], 190, '') }}">
                                <button type="submit" class="od-qa" data-role="opp-quote" title="Creates a draft proposal for you to review — nothing is sent"><span class="od-qi" style="background:#EFE9F7;color:#5B3E8A">{!! $svg('<path d="M6 3.5h8l4 4v13H6zM14 3.5v4h4M9 12.5h6M9 16.5h6"/>') !!}</span>Send quote</button>
                            </form>
                        @endif
                        @if ($links['book'])
                            <a href="{{ $links['book'] }}" class="od-qa" data-role="opp-book"><span class="od-qi" style="background:#E3F3EA;color:#17693F">{!! $svg('<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M8 3v4M16 3v4"/>') !!}</span>Book a call</a>
                        @endif
                        @if (! $links['textSnippets'] && ! $links['quote'] && ! $links['book'])
                            <p class="od-muted">Quick actions appear once this deal has a contact you can message or book.</p>
                        @endif
                    </div>
                </section>

                <section class="od-card od-details" data-role="od-details">
                    <div class="od-row od-pad"><b class="od-h">Details</b><span class="od-saves" data-od-saves>{!! $svg('<path d="M5 12.5l4.5 4.5L19 7.5"/>', 13) !!}<span data-od-saves-text>Saves as you go</span></span></div>

                    <div class="od-kv"><span>Value</span>
                        @if ($fieldsEditable)
                            <label class="od-ed od-money" data-od-field="value">
                                <span class="od-sym">{{ $detail['currencySymbol'] }}</span>
                                <input type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" value="{{ \App\Library\Crm\CrmMoney::toInput($opportunity->value_minor) }}" aria-label="Value" data-od-input>
                            </label>
                        @else
                            <span>{{ \App\Library\Crm\CrmMoney::format($opportunity->value_minor, $opportunity->currency_code) ?? '—' }}</span>
                        @endif
                    </div>

                    <div class="od-kv"><span>Contact status</span>
                        <div class="od-seg" role="group" aria-label="Contact status" data-od-field="contact_status">
                            @foreach ($ContactStatus::cases() as $option)
                                <button type="button" class="{{ $opportunity->contact_status === $option ? 'on' : '' }}" data-value="{{ $option->value }}" aria-pressed="{{ $opportunity->contact_status === $option ? 'true' : 'false' }}" @disabled(! $fieldsEditable)>{{ $option->label() }}</button>
                            @endforeach
                        </div>
                    </div>

                    <div class="od-kv"><span>Event date</span>
                        @if ($fieldsEditable)
                            <label class="od-ed" data-od-field="event_date">
                                <span class="{{ $opportunity->event_date ? '' : 'od-add' }}" data-od-date-label>
                                    @if ($opportunity->event_date){{ $opportunity->event_date->format('D, M j, Y') }}@else{!! $svg('<path d="M12 5v14M5 12h14"/>', 14) !!} Add date @endif
                                </span>
                                <input type="date" class="od-native" value="{{ $opportunity->event_date?->format('Y-m-d') }}" min="2000-01-01" max="2100-12-31" aria-label="Event date" data-od-input>
                            </label>
                            @if ($opportunity->event_date)<span></span>@endif
                        @else
                            <span>{{ $opportunity->event_date?->format('D, M j, Y') ?? '—' }}</span>
                        @endif
                    </div>

                    <div class="od-kv"><span>Package</span>
                        @if ($fieldsEditable)
                            <label class="od-ed" data-od-field="package">
                                <span class="{{ $opportunity->catalog_item_id ? '' : 'od-add' }}" data-od-select-label>{{ $detail['packages']->firstWhere('id', $opportunity->catalog_item_id)?->name ?? 'Choose package' }}</span>
                                {!! $svg('<path d="M7 10l5 5 5-5"/>', 14) !!}
                                <select class="od-native" aria-label="Package" data-od-input data-empty="Choose package">
                                    <option value="">No package</option>
                                    @foreach ($detail['packages'] as $package)
                                        <option value="{{ $package->uid }}" @selected($package->id === $opportunity->catalog_item_id)>{{ $package->name }}@if($package->isArchived()) (archived)@endif</option>
                                    @endforeach
                                </select>
                            </label>
                            @if ($detail['packagesTruncated'])
                                <input type="search" class="od-pkg-search" placeholder="Search all packages…" aria-label="Search packages" maxlength="100" autocomplete="off" data-od-pkg-search>
                            @endif
                        @else
                            <span>{{ $detail['packages']->firstWhere('id', $opportunity->catalog_item_id)?->name ?? '—' }}</span>
                        @endif
                    </div>

                    <div class="od-kv"><span>Owner</span>
                        @php $ownerUser = $opportunity->owner; $ownerName = $ownerUser ? trim($ownerUser->first_name.' '.$ownerUser->last_name) : null; @endphp
                        @if ($fieldsEditable)
                            <label class="od-ed" data-od-field="owner">
                                <span class="od-av" data-od-owner-av @if(! $ownerName) hidden @endif>{{ $ownerName ? \App\Library\Crm\CrmOpportunityDetail::initials($ownerName) : '' }}</span>
                                <span class="{{ $ownerName ? '' : 'od-add' }}" data-od-select-label>{{ $ownerName ?? 'Assign owner' }}</span>
                                {!! $svg('<path d="M7 10l5 5 5-5"/>', 14) !!}
                                <select class="od-native" aria-label="Owner" data-od-input data-empty="Assign owner">
                                    <option value="">Unassigned</option>
                                    @foreach ($detail['owners'] as $member)
                                        <option value="{{ $member->uid }}" @selected($member->id === $opportunity->owner_user_id)>{{ trim($member->first_name.' '.$member->last_name) ?: $member->email }}</option>
                                    @endforeach
                                    @if ($ownerUser && ! $detail['owners']->contains('id', $ownerUser->id))
                                        <option value="{{ $ownerUser->uid }}" selected disabled>{{ $ownerName }} (no longer a member)</option>
                                    @endif
                                </select>
                            </label>
                        @else
                            <span>{{ $ownerName ?? '—' }}</span>
                        @endif
                    </div>

                    <div class="od-kv"><span>Added</span><span>{{ $opportunity->created_at?->format('M j, Y · g:i A') }}</span></div>
                </section>
            </div>

            <div class="od-col">
                @if ($form)
                    <section class="od-card od-pad od-formcard" data-role="od-form-card">
                        <div class="od-row"><b class="od-h">From the form</b>@if ($form['url'])<a class="od-view" href="{{ $form['url'] }}" data-role="od-view-submission">View submission</a>@endif</div>
                        @foreach ($form['rows'] as $row)
                            <div class="od-fa"><span>{{ $row['label'] }}</span><b class="{{ $row['long'] ? 'od-msg' : '' }}">{{ $row['value'] }}</b></div>
                        @endforeach
                    </section>
                @else
                    <section class="od-card od-pad" data-role="od-contact-card">
                        <div class="od-row"><b class="od-h">Contact details</b>@if ($links['profile'])<a class="od-view" href="{{ $links['profile'] }}">Open contact</a>@endif</div>
                        @if ($contact)
                            <div class="od-fa"><span>Name</span><b>{{ $contact['name'] ?? '—' }}</b></div>
                            <div class="od-fa"><span>Phone</span><b>{{ \App\Library\Contacts\ContactPhone::pretty($contact['phone']) }}</b></div>
                            @php $mail = $detail['contactModel'] ? app(\App\Library\Contacts\ContactEmailIdentity::class)->status($detail['contactModel'])['email'] : null; @endphp
                            @if ($mail)<div class="od-fa"><span>Email</span><b>{{ $mail }}</b></div>@endif
                        @else
                            <p class="od-muted">No contact is linked to this opportunity.</p>
                        @endif
                        <div class="od-fa"><span>Source</span><b>{{ $opportunity->source === \App\Models\CrmOpportunity::SOURCE_MANUAL ? 'Added manually' : ucfirst($opportunity->source) }}</b></div>
                    </section>
                @endif

                @if ($contact && $detail['contactModel'])
                    <section class="od-card od-pad" data-role="od-tags-card">
                        <div class="od-row"><b class="od-h">Contact tags</b></div>
                        <x-tag-picker mode="live" :tags="$detail['contactTags']" :contact-uid="$contact['uid']" label="Add a tag to this contact" empty="No tags yet" data-role="opportunity-contact-tags" />
                    </section>
                @endif

                <section class="od-card od-pad od-activity">
                    <b class="od-h">Activity</b>
                    @if ($editable)
                        <form class="od-note" data-od-note autocomplete="off">
                            <textarea rows="1" maxlength="{{ \App\Models\CrmOpportunityNote::BODY_MAX }}" placeholder="Add a note…" aria-label="Add a note" data-od-note-input></textarea>
                            <button type="submit" class="od-btn od-b2" data-od-note-save>Save</button>
                        </form>
                        <p class="od-err" data-od-note-error hidden></p>
                    @endif
                    <ol class="od-tl" data-role="crm-history">
                        @foreach ($detail['timeline'] as $entry)
                            @include('customer.crm.opportunity._event', ['entry' => $entry])
                        @endforeach
                    </ol>
                </section>
            </div>
        </div>
    </section>

    @if ($links['browserCalling'] && $contact)
        @php
            $browserCalling = $links['browserCalling'];
            $contactUid = $contact['uid'];
            $displayName = $detail['name'];
            $profile = ['phone' => $contact['phone']];
        @endphp
        @include('customer.people._softphone')
    @endif
@endsection

@section('page-script')
    <script src="{{ asset('js/crm/opportunity-detail.js') }}?v=2"></script>
@endsection
