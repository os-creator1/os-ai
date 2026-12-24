{{--
    Google publishing queue (docs/product/GBP-PUBLISHING.md).

    Drafted posts, photo uploads and review replies for this Business's Google profile. Nothing reaches Google until a
    person ticks items and approves them; that approval is recorded per item (Google's API policy asks for prior,
    specific, express consent). Every value is rendered with escaped Blade output only.
--}}
@extends('layouts/contentLayoutMaster')

@section('title', 'Google posts and replies')

@php
    $route = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.gbp-queue.'.$name, array_merge([$workspaceUid, $businessUid], $extra));
    $kindLabel = ['post' => 'Post', 'photo' => 'Photo', 'review_reply' => 'Review reply'];
    $statusLabel = ['approved' => 'Approved — sending soon', 'sending' => 'Sending', 'published' => 'On Google', 'failed' => 'Not sent', 'rejected' => 'Removed'];
    $reasonLabel = [
        'waiting_for_google' => 'waiting for a connected, verified Google location',
        'outcome_unknown' => 'Google did not answer in time; check the profile before trying again',
        'photo_unavailable' => 'the photo is no longer on your website',
        'review_not_on_location' => 'the review belongs to another location',
        'not_sendable' => 'the text is empty or too long',
        'already_replied' => 'the review was already answered on Google',
        'reply_rejected' => 'Google did not show the reply',
        'reveals_private_data' => 'the reply repeats personal details from the review',
        'review_not_seen' => 'the review could not be re-read',
        'duplicate_photo' => 'the same picture is already on Google',
        'photo_excluded' => 'this photo was marked not to be used',
    ];
@endphp

@section('content')
<div class="container-fluid px-0" data-page="gbp-queue">
    <div class="d-flex flex-wrap justify-content-between align-items-start mb-2">
        <div>
            <h1 class="h3 mb-50">Google posts and replies</h1>
            <p class="text-muted mb-0">A fresh photo post every week, your website photos on your Google profile, and a reply to every review. We draft them; nothing goes to Google until you approve it.</p>
        </div>
        @if($canManage && ($selfManaged ?? false))
            <x-button :href="route('customer.workspaces.businesses.gbp-automation.show', [$workspaceUid, $businessUid])" variant="secondary" class="mt-1">Automation settings</x-button>
        @endif
        @if($enabled && $canManage && $hasBinding)
            <form method="POST" action="{{ $route('draft') }}" class="mt-1">
                @csrf
                <x-button type="submit" variant="secondary" icon="sparkles">Draft from my website now</x-button>
            </form>
        @endif
    </div>

    <x-flash-alert class="mb-2" />

    @unless($enabled)
        <x-alert variant="info" class="mb-2" title="Google publishing is not switched on yet">Nothing is drafted or sent to Google until it is. Your Google connection stays read-only.</x-alert>
    @endunless

    @if($enabled && ! $hasBinding)
        <x-alert variant="warning" class="mb-2" title="Connect your Google Business Profile first">Choose your Google location on the Google Business Profile page; drafts start the next day.</x-alert>
    @endif

    @if($autopilot->isNotEmpty())
        <div class="card mb-2" data-section="autopilot">
            <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-1">
                <p class="mb-0">Your agency publishes some routine items automatically:
                    {{ $autopilot->map(fn ($a) => strtolower(\App\Library\GbpAutopilot\Authorizations::OPERATIONS[$a->operation][0] ?? $a->operation))->unique()->implode('; ') }}.</p>
                @if($canManage)
                    <form method="POST" action="{{ $route('autopilot.stop') }}">
                        @csrf
                        <x-button type="submit" variant="secondary">Stop automatic publishing</x-button>
                    </form>
                @endif
            </div>
        </div>
    @endif

    <div class="card mb-2" data-section="drafts">
        <div class="card-body">
            <h2 class="h5 mb-1">Waiting for your approval ({{ $drafts->count() }})</h2>
            @if($drafts->isEmpty())
                <p class="text-muted mb-0">Nothing to approve right now.</p>
            @else
                @foreach($drafts as $item)
                    <div class="border rounded p-1 mb-1" data-item="{{ $item->uid }}">
                        <div class="d-flex flex-wrap align-items-start gap-1">
                            @if($canManage)
                                <input class="form-check-input mt-25" type="checkbox" name="items[]" value="{{ $item->uid }}" form="gbp-bulk" id="item-{{ $item->uid }}" aria-label="Select this {{ strtolower($kindLabel[$item->kind] ?? 'item') }}">
                            @endif
                            @if($item->asset)
                                <img src="{{ $item->asset->url() }}" alt="{{ $item->asset->alt_text }}" width="96" height="72" class="rounded" style="object-fit: cover">
                            @endif
                            <div class="flex-grow-1" style="min-width: 240px">
                                <div class="fw-bold">{{ $kindLabel[$item->kind] ?? $item->kind }}
                                    @if($item->binding?->businessLocation)
                                        <span class="text-muted fw-normal">· {{ $item->binding->businessLocation->name }}</span>
                                    @endif
                                </div>
                                @if($item->kind === 'review_reply')
                                    <div class="text-muted small mb-50">
                                        {{ str_repeat('★', (int) $item->review_rating) }}{{ str_repeat('☆', max(0, 5 - (int) $item->review_rating)) }}
                                        @if($item->review_excerpt) — “{{ $item->review_excerpt }}”@endif
                                    </div>
                                @endif
                                @if($item->kind !== 'photo' && $canManage)
                                    <form method="POST" action="{{ $route('update', [$item->uid]) }}">
                                        @csrf
                                        <label class="visually-hidden" for="body-{{ $item->uid }}">Text</label>
                                        <textarea class="form-control mb-50" id="body-{{ $item->uid }}" name="body" rows="3" maxlength="{{ $item->kind === 'post' ? 1500 : 4000 }}">{{ $item->body }}</textarea>
                                        <x-button type="submit" variant="ghost" size="sm">Save text</x-button>
                                    </form>
                                @elseif($item->kind !== 'photo')
                                    <p class="mb-0">{{ $item->body }}</p>
                                @else
                                    <p class="text-muted mb-0">Adds this website photo to your Google profile.</p>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach

                @if($canManage)
                    <form method="POST" id="gbp-bulk" class="d-flex flex-wrap gap-1 mt-1">
                        @csrf
                        <x-button type="submit" variant="primary" icon="check" formaction="{{ $route('approve') }}" :disabled="! $enabled">Approve selected</x-button>
                        <x-button type="submit" variant="secondary" formaction="{{ $route('reject') }}">Remove selected</x-button>
                    </form>
                    <p class="text-muted small mt-50 mb-0">Approved items go to Google within a few minutes. We tell the business owner about every change.</p>
                @endif
            @endif
        </div>
    </div>

    @if($waiting->isNotEmpty())
        <div class="card mb-2" data-section="waiting">
            <div class="card-body">
                <h2 class="h5 mb-1">Approved</h2>
                <ul class="mb-0">
                    @foreach($waiting as $item)
                        <li>{{ $kindLabel[$item->kind] ?? $item->kind }} — {{ $statusLabel[$item->status] ?? $item->status }}@if($item->failure_reason) ({{ $reasonLabel[$item->failure_reason] ?? 'waiting to retry' }})@endif</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    @if($done->isNotEmpty())
        <div class="card" data-section="history">
            <div class="card-body">
                <h2 class="h5 mb-1">Recent</h2>
                <ul class="mb-0">
                    @foreach($done as $item)
                        <li>{{ $kindLabel[$item->kind] ?? $item->kind }} — {{ $statusLabel[$item->status] ?? $item->status }}@if($item->status === 'failed' && $item->failure_reason) ({{ $reasonLabel[$item->failure_reason] ?? 'Google refused it' }})@endif
                            @if($item->published_at)<span class="text-muted">· {{ $item->published_at->diffForHumans() }}</span>@endif
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif
</div>
@endsection
