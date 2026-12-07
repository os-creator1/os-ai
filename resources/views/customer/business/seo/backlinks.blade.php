{{--
    SEO > Backlinks — "Links from other websites to yours."

    Three lists (Opportunities, Requests sent, Verified links), the strongest actionable item first, and ONE drawer. The
    drawer is server-rendered for a record, so the Business Home next step (which links to `backlinks.show`) and the
    "Review request" button below open the SAME record in the SAME drawer, with or without JavaScript.

    Every value is rendered with escaped Blade output. A quote, a venue name and a page title all come from a third-party
    web page and are never printed raw. Nothing here sends anything except the "Approve and send" button, which posts to
    backlinks.approve. "Copy message" is a browser-only copy: it changes no state and marks nothing sent.
--}}
@extends('layouts/contentLayoutMaster')

@section('title', 'SEO — Backlinks')

@section('page-style')
    @include('customer.business.seo._backlinks-style')
@endsection

@php
    use App\Enums\Seo\SeoBacklinkStatus;
    use App\Enums\Seo\SeoBacklinkType;
    use App\Library\Seo\Backlinks\BacklinkPresenter;

    $routeBase = 'customer.workspaces.businesses.seo.backlinks.';
    $params = [$workspaceUid, $businessUid];
    $opportunities = $overview['opportunities'];
    $requests = $overview['requests'];
    $verified = $overview['verified'];
    $dismissed = $overview['dismissed'];
    $verifiedThisMonth = $verified->filter(fn ($o) => $o->verified_at && $o->verified_at->isSameMonth(now()))->count();
    $plural = fn (int $n, string $one, string $many) => $n . ' ' . ($n === 1 ? $one : $many);
    $when = fn ($d) => $d ? $d->format('M j, Y \a\t g:i A') : '';
@endphp

@section('content')
<div class="bl-page" data-page="seo-backlinks">
    <div class="bl-stack" style="gap:6px">
        <p class="bl-small"><a href="{{ route('customer.workspaces.businesses.seo.index', $params) }}" data-role="back-to-overview">&larr; SEO overview</a></p>
        <h1>Backlinks</h1>
        <p class="bl-sub">Links from other websites to yours. They help people find you.</p>
    </div>

    <x-flash-alert />

    <div class="bl-summary" data-role="backlinks-summary">
        <b>{{ $verifiedThisMonth }}</b>
        <span class="bl-small bl-muted">newly verified {{ $verifiedThisMonth === 1 ? 'link' : 'links' }} in {{ now()->format('F') }}</span>
    </div>

    @if($canManage)
        <details class="bl-card bl-add" data-role="add-source" @if($errors->any()) open @endif>
            <summary>Add a venue website or a page that mentions you</summary>
            <p class="bl-small bl-muted" style="margin-bottom:12px">Use this when we have no website address for a venue. We only read the public page you give us, on a schedule, and show what we actually find on it.</p>
            <form method="POST" action="{{ route($routeBase . 'sources.store', $params) }}">
                @csrf
                <label class="bl-field">Venue name
                    <input name="venue_name" value="{{ old('venue_name') }}" maxlength="191" required autocomplete="off">
                </label>
                <label class="bl-field">Website or page address
                    <input name="url" value="{{ old('url') }}" maxlength="2048" required placeholder="https://" autocomplete="off">
                </label>
                @error('venue_name')<p class="bl-small" style="color:#9A2A22;grid-column:1/-1">{{ $message }}</p>@enderror
                @error('url')<p class="bl-small" style="color:#9A2A22;grid-column:1/-1">{{ $message }}</p>@enderror
                <div class="bl-add-actions"><button class="bl-btn" type="submit">Save</button></div>
            </form>
        </details>
    @endif

    {{-- Opportunities --}}
    <div class="bl-group"><h2>Opportunities</h2><span class="bl-muted" data-role="count-opportunities">{{ $opportunities->count() }}</span></div>
    @forelse($opportunities as $i => $item)
        @php [$pillTone, $pillText] = BacklinkPresenter::pill($item); @endphp
        <article class="bl-card bl-opp {{ $i === 0 ? 'bl-first' : '' }}" data-role="opportunity" data-opportunity="{{ $item->uid }}" data-type="{{ $item->type->value }}">
            <div class="bl-grow">
                <div class="bl-row">
                    @if($i === 0)<span class="bl-pill bl-rose">Strongest opportunity</span>@endif
                    <span class="bl-pill {{ $item->type === SeoBacklinkType::BrokenLink || $item->type === SeoBacklinkType::LostLink ? 'bl-warn' : '' }}">{{ BacklinkPresenter::typeLabel($item) }}</span>
                    @if($item->status !== SeoBacklinkStatus::Open)<span class="bl-pill bl-{{ $pillTone }}">{{ $pillText }}</span>@endif
                    @if($item->check_pending)<span class="bl-pill bl-warn" data-role="check-pending">Check pending</span>@endif
                </div>
                <h3>{{ $item->venue->name }}</h3>
                <p>{{ BacklinkPresenter::headline($item) }}</p>
                @php $lines = BacklinkPresenter::whyLines($item); @endphp
                @if(count($lines) > 0)
                    <p class="bl-small bl-muted"><b>{{ $i === 0 ? 'Why this first:' : 'Why it’s relevant:' }}</b> {{ $lines[0] }}</p>
                @endif
            </div>
            <a class="bl-btn {{ $i === 0 ? '' : 'bl-ghost' }}" href="{{ route($routeBase . 'show', [...$params, $item->uid]) }}" data-role="open-opportunity">{{ $item->status === SeoBacklinkStatus::SendFailed ? 'Try again' : ($item->type === SeoBacklinkType::BrokenLink ? 'Fix the link' : 'Review request') }}</a>
        </article>
    @empty
        <div class="bl-empty" data-role="empty-opportunities">No new opportunities. Nothing needed from you.</div>
    @endforelse

    {{-- Requests sent --}}
    <div class="bl-group"><h2>Requests sent</h2><span class="bl-muted" data-role="count-requests">{{ $requests->count() }}</span></div>
    @forelse($requests as $item)
        <article class="bl-card bl-opp" data-role="request-sent" data-opportunity="{{ $item->uid }}">
            <div class="bl-grow">
                <div class="bl-row">
                    <span class="bl-pill bl-warn">Waiting for the venue</span>
                    @if($item->check_pending)<span class="bl-pill bl-warn" data-role="check-pending">Check pending</span>@endif
                </div>
                <h3>{{ $item->venue->name }}</h3>
                <p class="bl-small" data-role="sent-by">Sent by <b>{{ trim((string) $item->request?->approvedBy?->displayName()) ?: 'a teammate' }}</b> on {{ $when($item->sent_at) }}</p>
                <p class="bl-small bl-muted">To {{ $item->request?->to_email }}</p>
                @if($item->check_pending)
                    <div class="bl-note" role="status"><span><b>Couldn’t check the venue website. We will try again.</b> No link verified yet. Your request is still recorded.</span></div>
                @endif
            </div>
            <a class="bl-btn bl-ghost" href="{{ route($routeBase . 'show', [...$params, $item->uid]) }}">View request</a>
        </article>
    @empty
        <div class="bl-empty" data-role="empty-requests">No requests are waiting.</div>
    @endforelse

    {{-- Verified links --}}
    <div class="bl-group"><h2>Verified links</h2><span class="bl-muted" data-role="count-verified">{{ $verified->count() }}</span></div>
    @forelse($verified as $item)
        <article class="bl-card bl-opp" data-role="verified-link" data-opportunity="{{ $item->uid }}">
            <div class="bl-grow">
                <div class="bl-row">
                    <span class="bl-pill bl-ok">Verified {{ $item->verified_at?->format('M j, Y') }}</span>
                    @if($item->check_pending)<span class="bl-pill bl-warn" data-role="check-pending">Check pending</span>@endif
                </div>
                <h3>{{ $item->venue->name }}</h3>
                <dl class="bl-kv">
                    <dt>From</dt><dd><a class="bl-url" href="{{ $item->evidence['page_url'] ?? '#' }}" target="_blank" rel="noopener noreferrer nofollow">{{ $item->evidence['page_url'] ?? '' }}</a></dd>
                    <dt>Opens</dt><dd>{{ $item->verified_link_url }}</dd>
                </dl>
                @if($item->check_pending)
                    <div class="bl-note" role="status"><span><b>Couldn’t check the venue website. We will try again.</b> Last verified result: link found {{ $when($item->verified_at) }}.</span></div>
                @endif
            </div>
            <a class="bl-btn bl-ghost" href="{{ route($routeBase . 'show', [...$params, $item->uid]) }}">View request</a>
        </article>
    @empty
        <div class="bl-empty" data-role="empty-verified">A link appears here only after MotionGrove finds it on the other website.</div>
    @endforelse

    @if($dismissed->isNotEmpty())
        <div class="bl-stack" style="gap:2px" data-role="dismissed">
            @foreach($dismissed as $item)
                <div class="bl-off bl-small bl-muted">
                    <span>{{ $item->venue->name }}: {{ $item->status === SeoBacklinkStatus::Blocked ? 'won’t be suggested again' : 'dismissed' }}</span>
                    @if($canManage)
                        <form method="POST" action="{{ route($routeBase . 'restore', [...$params, $item->uid]) }}">@csrf<button class="bl-link" type="submit">Undo</button></form>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    <p class="bl-small bl-muted">Where these come from: your completed bookings and won deals, the venue named on the contact, that contact’s website, and addresses you add here. We read only public venue pages, and we never invent a mention, a contact or a link.</p>
</div>

@if($open !== null)
    @include('customer.business.seo._backlinks-drawer', ['item' => $open])
@endif
@endsection
