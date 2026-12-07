@extends(request()->query('fragment') === '1' ? 'customer.business.calendar._fragment' : 'customer.business.calendar._frame')

@section('title', 'Calendar')
@section('calendar-active', 'schedule')

@section('vendor-style')
    {{-- FullCalendar v5.7.2's own stylesheet. The vendored JS bundle does NOT inject it, so without
         this link the grid has no table layout, no borders and collapsed day columns. It is not in
         the Mix manifest, so it is referenced directly (as the script below is). When the schedule is
         reached by a tab swap instead of a page load, _scripts.blade.php loads it on demand. --}}
    <link rel="stylesheet" href="{{ asset('vendors/css/calendars/fullcalendar.min.css') }}">
@endsection

@section('vendor-script')
    {{-- Vendored FullCalendar v5.7.2 (public/vendors/js/calendar/fullcalendar.min.js). --}}
    <script src="{{ asset('vendors/js/calendar/fullcalendar.min.js') }}"></script>
@endsection

@section('calendar-section')
    @php
        // Implementation Contract 15 §12.D — presentation only.
        //
        // Everything below was decided before this view rendered: the Location
        // was authorized through LocationAccessGuard, and $appointments (the
        // grid's events) was read for THAT Location alone. Nothing here
        // re-derives an authorization answer. Grid navigation is plain links (a
        // range swap re-requests this same page for its section only). The
        // Booked calls panel is a separate, range-independent read of the same
        // authorized Location, answered by BookedCallsController behind the
        // same three gates.
        $scope = [$workspace->uid, $business->uid, $location->uid];
        // `days` is only carried when it is not the classic 7, so the everyday URL stays clean.
        $link = static fn (string $view, string $date) => route('customer.workspaces.businesses.calendar.schedule', $scope)
            . '?' . http_build_query(['view' => $view, 'date' => $date] + ($view === 'week' && $days !== 7 ? ['days' => $days] : []));
        $rangeLabel = $view === 'day'
            ? $anchor->format('l j F Y')
            : $rangeFrom->format('j M') . ' – ' . $rangeTo->copy()->subDay()->format('j M Y');
    @endphp

    @foreach (['flash_success' => 'success', 'flash_info' => 'neutral', 'flash_error' => 'danger'] as $key => $variant)
        @if (session($key))
            <x-alert :dismissible="true" :variant="$variant" class="mb-2" role="status">{{ session($key) }}</x-alert>
        @endif
    @endforeach

    <div data-section="calendar-schedule">
        <div class="calendar-toolbar">
            <div class="calendar-toolbar-nav">
                <x-button variant="secondary" size="sm" :href="$link($view, $todayAnchor)" data-role="calendar-today" data-calendar-nav>Today</x-button>

                <div class="calendar-toolbar-steps" role="group" aria-label="Move through time">
                    <a href="{{ $link($view, $previous) }}" data-role="calendar-prev" data-calendar-nav aria-label="Previous {{ $view }}">
                        <x-ds-icon name="chevron-left" size="16" aria-hidden="true" />
                    </a>
                    <a href="{{ $link($view, $next) }}" data-role="calendar-next" data-calendar-nav aria-label="Next {{ $view }}">
                        <x-ds-icon name="chevron-right" size="16" aria-hidden="true" />
                    </a>
                </div>

                <h2 class="calendar-range-label mb-0" data-role="calendar-range">{{ $rangeLabel }}</h2>
            </div>

            <div class="d-flex align-items-center flex-wrap" style="gap: .75rem;">
                <a href="#booked-calls" class="calendar-upcoming-link" data-role="booked-calls-jump" data-bc-jump>
                    <span data-bc-upcoming-count>{{ $bookedCounts['upcoming'] }}</span> upcoming <span data-bc-upcoming-noun>{{ $bookedCounts['upcoming'] === 1 ? 'call' : 'calls' }}</span> <span aria-hidden="true">↓</span>
                </a>
                <div class="calendar-view-switch" role="group" aria-label="Calendar view">
                    <a class="{{ $view === 'day' ? 'is-active' : '' }}" data-role="view-day" data-calendar-nav href="{{ $link('day', $dayAnchor) }}"
                       @if ($view === 'day') aria-current="page" @endif>Day</a>
                    <a class="{{ $view === 'week' ? 'is-active' : '' }}" data-role="view-week" data-calendar-nav href="{{ $link('week', $anchor->toDateString()) }}"
                       @if ($view === 'week') aria-current="page" @endif>Week</a>
                </div>

                <x-button variant="primary" size="sm" icon="plus" data-role="new-appointment"
                          :href="route('customer.workspaces.businesses.calendar.appointments.create', $scope) . '?date=' . $anchor->toDateString()">
                    New appointment
                </x-button>
            </div>
        </div>

        {{-- FullCalendar mounts here. The <details> below carries the same data,
             server-rendered — usable even if the script never runs. The events ride along
             as inert JSON (a script of type application/json never executes), so a section
             swap can hand them to FullCalendar without running any inline script. --}}
        <div id="calendar-grid-wrap">
            <div id="calendar-grid" data-role="calendar-grid"
                 data-view="{{ $view }}"
                 data-date="{{ $anchor->toDateString() }}"
                 data-range-start="{{ $rangeFrom->toDateString() }}"
                 data-days="{{ $view === 'day' ? 1 : $days }}"
                 data-today="{{ now($timezone)->toDateString() }}"
                 data-create-url="{{ route('customer.workspaces.businesses.calendar.appointments.create', $scope) }}"></div>
            <script type="application/json" data-role="calendar-events">@json($events, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS)</script>
        </div>

        <p class="calendar-hint mt-1 mb-2" data-role="calendar-hint">
            Click a time slot to create an appointment.
        </p>
    </div>

    {{-- Every call of this Location across all dates. Independent of the grid above: nothing about the visible range feeds it. --}}
    @include('customer.business.calendar._booked-calls')
@endsection
