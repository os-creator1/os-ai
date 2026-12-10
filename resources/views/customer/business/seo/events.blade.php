{{--
    Local SEO "After every event".

    Recently finished events (a completed appointment, or a won deal whose event date has passed). For each one the owner
    confirms the venue and its city and adds a few photos — one action that puts real photos on the website, a real local
    detail on the area page (after the next rebuild) and the venue on the Backlinks list. Plus one switch: ask every client
    for a Google review automatically after their event.

    The review request is the same fixed, plain wording for everyone: no rating question, no "only if you loved it", no
    incentive, no quota. Every value below is rendered with escaped Blade output only.
--}}
@extends('layouts/contentLayoutMaster')

@section('title', 'SEO — Events')

@php
    $pending = $followUps->where('status', 'pending');
    $recent = $followUps->where('status', '!=', 'pending');
    $reviewLabel = [
        'scheduled' => 'Review request scheduled',
        'sending' => 'Review request sending',
        'sent' => 'Review request sent',
        'failed' => 'Review request failed',
    ];
    $skipReason = [
        'automation_off' => 'automatic requests were off',
        'no_contact' => 'no client is linked to this event',
        'contact_unsubscribed' => 'the client has opted out of texts',
        'no_phone' => 'the client has no mobile number',
        'no_location' => 'no location is set up',
        'no_review_link' => 'no review link is saved',
        'asked_recently' => 'the client was asked recently',
        'sender_rejected' => 'no texting number is ready',
    ];
    $route = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.seo.events.'.$name, array_merge([$workspaceUid, $businessUid], $extra));
@endphp

@section('content')
<div class="container-fluid px-0" data-page="local-seo-events">
    <div class="d-flex flex-wrap justify-content-between align-items-start mb-2">
        <div>
            <h1 class="h3 mb-50">After every event</h1>
            <p class="text-muted mb-0">Confirm where each event was and add a few photos. Each one adds real photos to your website, a real local detail for that area's page, and a venue you can ask for a link.</p>
        </div>
        @if($canManage)
            <form method="POST" action="{{ $route('sync') }}" class="mt-1">
                @csrf
                <x-button type="submit" variant="secondary" icon="refresh-cw">Check for finished events</x-button>
            </form>
        @endif
    </div>

    <x-flash-alert class="mb-2" />

    <div class="card mb-2" data-section="review-automation">
        <div class="card-body">
            <h2 class="h5">Ask every client for a review automatically</h2>
            <p class="text-muted mb-1">The day after each event we text the client one short thank-you with your Google review link. Everyone is asked the same way; nobody is asked twice within 90 days, opted-out clients are never texted, and quiet hours are respected.</p>
            @unless($hasReviewLink)
                <x-alert variant="warning" class="mb-1" title="Save your Google review link first">Add it on the Reviews page; requests are skipped until it is saved.</x-alert>
            @endunless
            @if($canManage)
                <form method="POST" action="{{ $route('settings') }}" class="d-flex flex-wrap align-items-center gap-1">
                    @csrf
                    <input type="hidden" name="auto_review_requests" value="0">
                    <div class="form-check form-switch me-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="auto_review_requests" name="auto_review_requests" value="1" @checked($settings->auto_review_requests)>
                        <label class="form-check-label" for="auto_review_requests">Send automatically</label>
                    </div>
                    <label class="me-50" for="review_delay_hours">Hours after the event day ends</label>
                    <input class="form-control me-1" style="max-width: 6rem" type="number" id="review_delay_hours" name="review_delay_hours" min="{{ \App\Models\BusinessLocalSeoSetting::MIN_DELAY_HOURS }}" max="{{ \App\Models\BusinessLocalSeoSetting::MAX_DELAY_HOURS }}" value="{{ $settings->delayHours() }}">
                    <x-button type="submit" variant="primary">Save</x-button>
                </form>
            @else
                <p class="mb-0">Automatic requests are {{ $settings->auto_review_requests ? 'on' : 'off' }}.</p>
            @endif
        </div>
    </div>

    <h2 class="h5 mb-1">Waiting for you ({{ $pending->count() }})</h2>
    @forelse($pending as $event)
        <div class="card mb-1" data-role="event-followup" data-uid="{{ $event->uid }}">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between">
                    <div>
                        <strong>{{ $event->event_date->toFormattedDateString() }}</strong>
                        @if($canSeeContacts && isset($contactNames[$event->contact_id]))
                            <span class="text-muted">· {{ $contactNames[$event->contact_id] }}</span>
                        @endif
                        @if($event->review_state)
                            <span class="badge bg-light-secondary ms-50">{{ $event->review_state === 'skipped' ? 'No review request: '.($skipReason[$event->review_reason] ?? 'not eligible') : ($reviewLabel[$event->review_state] ?? '') }}</span>
                        @endif
                    </div>
                </div>
                @if($canManage)
                    <form method="POST" action="{{ $route('complete', [$event->uid]) }}" enctype="multipart/form-data" class="row g-1 mt-50">
                        @csrf
                        <div class="col-md-4">
                            <label class="form-label" for="venue-{{ $event->uid }}">Venue</label>
                            <input class="form-control" id="venue-{{ $event->uid }}" name="venue_name" maxlength="160" value="{{ $event->venue_name }}" placeholder="Where was it?">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="city-{{ $event->uid }}">City</label>
                            <input class="form-control" id="city-{{ $event->uid }}" name="venue_city" maxlength="120" value="{{ $event->venue_city }}" list="service-areas">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="photos-{{ $event->uid }}">Photos (up to {{ \App\Library\LocalSeo\EventFollowUpCompleter::MAX_PHOTOS }})</label>
                            <input class="form-control" type="file" id="photos-{{ $event->uid }}" name="photos[]" accept="image/*" multiple>
                        </div>
                        <div class="col-md-2 d-flex align-items-end gap-50">
                            <x-button type="submit" variant="primary">Done</x-button>
                        </div>
                    </form>
                    <form method="POST" action="{{ $route('skip', [$event->uid]) }}" class="mt-50">
                        @csrf
                        <button type="submit" class="btn btn-link p-0 text-muted">Skip this event</button>
                    </form>
                @endif
            </div>
        </div>
    @empty
        <p class="text-muted">Nothing waiting. Finished events appear here automatically: completed appointments, and won deals whose event date has passed.</p>
    @endforelse

    <datalist id="service-areas">
        @foreach($serviceAreas as $area)
            <option value="{{ $area }}"></option>
        @endforeach
    </datalist>

    @if($recent->isNotEmpty())
        <h2 class="h5 mt-2 mb-1">Recently done</h2>
        <div class="table-responsive">
            <table class="table table-sm">
                <thead><tr><th>Date</th><th>Venue</th><th>City</th><th>Photos</th><th>Review request</th></tr></thead>
                <tbody>
                @foreach($recent as $event)
                    <tr data-role="event-done" data-uid="{{ $event->uid }}">
                        <td>{{ $event->event_date->toFormattedDateString() }}{{ $event->status === 'skipped' ? ' (skipped)' : '' }}</td>
                        <td>{{ $event->venue_name ?? '—' }}</td>
                        <td>{{ $event->venue_city ?? '—' }}</td>
                        <td>{{ count((array) $event->photo_asset_uids) }}</td>
                        <td>{{ $event->review_state === 'skipped' ? 'Not sent: '.($skipReason[$event->review_reason] ?? 'not eligible') : ($reviewLabel[$event->review_state] ?? '—') }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
