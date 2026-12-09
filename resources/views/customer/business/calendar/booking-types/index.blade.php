@extends(request()->query('fragment') === '1' ? 'customer.business.calendar._fragment' : 'customer.business.calendar._frame')

@section('title', 'Booking types')
@section('calendar-active', 'booking-types')

@section('calendar-section')
    @php
        // Implementation Contract 15 §5.1 / §12.B — presentation only. Every
        // authorization answer was decided before this view rendered; nothing
        // here re-derives one, and no control is shown that the write path
        // would refuse. A public link is printed only when the manager's own
        // readiness check says the public page would actually answer.
        $scope = [$workspace->uid, $business->uid, $location->uid];
        // The stored colour is free text; only a plain hex or colour keyword becomes a CSS value.
        $accent = static fn ($color) => is_string($color) && preg_match('/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20})$/', $color) ? $color : null;
    @endphp

    @php
        // Names that differ only by punctuation, spacing or case read the same to a customer.
        $nameKey = static fn ($n) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(preg_replace('/\([^)]*\)/', '', (string) $n))));
        $dupes = $bookingTypes->count() > 1 && $bookingTypes->map(fn ($t) => $nameKey($t->name))->unique()->count() === 1;
        $words = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine'];
    @endphp

    <div data-section="booking-types-list" class="bt-wrap">
        <p class="bt-intro">
            What customers can book at <strong>{{ $location->name ?: 'this location' }}</strong>.
            <span class="bt-intro-note">Booking types aren't shared between locations.</span>
        </p>

        @if ($dupes)
            <div class="bt-warn" role="note" data-role="booking-types-duplicate-names">
                <x-ds-icon name="alert-circle" size="18" aria-hidden="true" />
                <span class="bt-warn-text">All {{ strtolower($words[$bookingTypes->count()] ?? (string) $bookingTypes->count()) }} booking types are named almost the same: <strong>&ldquo;{{ $bookingTypes->first()->name }}&rdquo;</strong>. Customers see these names, so give each a clear one.</span>
                <a href="{{ route('customer.workspaces.businesses.calendar.booking-types.edit', array_merge($scope, [$bookingTypes->first()->uid])) }}" class="bt-warn-link">Rename</a>
            </div>
        @endif

        @if ($bookingTypes->isEmpty())
            <div class="cx-card">
                <div class="cx-card-body">
                    <x-empty-state icon="tag" title="No booking types yet." description="Add one to describe what can be booked here.">
                        <x-slot name="action">
                            <x-button variant="primary" icon="plus" :href="route('customer.workspaces.businesses.calendar.booking-types.create', $scope)">Add booking type</x-button>
                        </x-slot>
                    </x-empty-state>
                </div>
            </div>
        @else
            <section class="bt-list" data-role="booking-types-table">
                @foreach ($bookingTypes as $bookingType)
                    @php
                        $state = $readiness[$bookingType->id] ?? ['ready' => false, 'reason' => null];
                        $editUrl = route('customer.workspaces.businesses.calendar.booking-types.edit', array_merge($scope, [$bookingType->uid]));
                        $publicUrl = route('public.booking.show', [$bookingType->public_booking_uuid]);
                        $shortUrl = \Illuminate\Support\Str::limit(preg_replace('#^https?://#', '', $publicUrl), 38, '…');
                        $reason = (string) ($state['reason'] ?? '');
                        // The readiness reason names the missing step; point at the page that fixes it.
                        $fix = match (true) {
                            str_starts_with($reason, 'No one is assigned') => ['label' => 'Assign staff', 'url' => $editUrl.'#team'],
                            str_starts_with($reason, 'No working hours') => ['label' => 'Set working hours', 'url' => route('customer.workspaces.businesses.calendar.availability.index', $scope)],
                            str_starts_with($reason, 'Invalid scheduling') => ['label' => 'Fix settings', 'url' => $editUrl],
                            default => null,
                        };
                    @endphp
                    <article class="bt-row bt-card" data-booking-type="{{ $bookingType->uid }}"
                             @if ($accent($bookingType->color)) style="--bt-accent: {{ $accent($bookingType->color) }}" @endif>
                        <span class="bt-bar" aria-hidden="true"></span>
                        <div class="bt-main">
                            <div class="bt-title">
                                <h2 class="bt-card-name">{{ $bookingType->name }}</h2>
                                <span class="bt-pill {{ $bookingType->is_active ? 'is-on' : '' }}">{{ $bookingType->is_active ? 'Active' : 'Inactive' }}</span>
                            </div>
                            <div class="bt-facts"><span><x-ds-icon name="clock" size="15" aria-hidden="true" />{{ $bookingType->duration_minutes }} min</span></div>
                            @if ($bookingType->is_active && ! $state['ready'])
                                <div class="bt-notready" data-role="booking-link-unavailable">
                                    <x-ds-icon name="alert-circle" size="16" aria-hidden="true" />
                                    <span><strong>Not bookable yet.</strong> {{ $reason }}</span>
                                    @if ($fix)
                                        <a href="{{ $fix['url'] }}" class="bt-warn-link">{{ $fix['label'] }}</a>
                                    @endif
                                </div>
                            @elseif (! $bookingType->is_active)
                                <p class="bt-inactive">Inactive, so customers cannot book it. Open it to activate.</p>
                            @endif
                        </div>
                        <div class="bt-actions">
                            @if ($bookingType->is_active && $state['ready'])
                                <div class="bt-link" title="{{ $publicUrl }}">
                                    <x-ds-icon name="link" size="14" aria-hidden="true" />
                                    <span>{{ $shortUrl }}</span>
                                    <span class="bt-copied" data-copy-feedback hidden role="status"></span>
                                    <button type="button" class="bt-ib is-bare" data-role="copy-public-link" data-copy-link="{{ $publicUrl }}"
                                            aria-label="Copy booking link for {{ $bookingType->name }}" title="Copy link"><x-ds-icon name="copy" size="15" aria-hidden="true" /></button>
                                </div>
                                <a href="{{ $publicUrl }}" target="_blank" rel="noopener" class="bt-ib" data-role="open-public-page"
                                   aria-label="Open booking page for {{ $bookingType->name }}" title="Open booking page"><x-ds-icon name="external-link" size="16" aria-hidden="true" /></a>
                            @endif
                            <a href="{{ $editUrl }}" class="bt-edit">Edit</a>
                            <details class="bt-more">
                                <summary class="bt-ib" aria-label="More actions for {{ $bookingType->name }}"><svg class="ds-icon" viewBox="0 0 24 24" width="17" height="17" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="19" cy="12" r="1.4"/></svg></summary>
                                <div class="bt-menu">
                                    <form method="POST" action="{{ route('customer.workspaces.businesses.calendar.booking-types.active', array_merge($scope, [$bookingType->uid])) }}">
                                        @csrf
                                        <input type="hidden" name="is_active" value="{{ $bookingType->is_active ? 0 : 1 }}">
                                        <button type="submit" data-role="toggle-booking-type-active">{{ $bookingType->is_active ? 'Pause booking type' : 'Activate booking type' }}</button>
                                    </form>
                                </div>
                            </details>
                        </div>
                    </article>
                @endforeach
            </section>
            <p class="bt-foot"><x-ds-icon name="copy" size="13" aria-hidden="true" /> Copy link gives you the full booking page address to paste anywhere.</p>
        @endif
    </div>
@endsection
