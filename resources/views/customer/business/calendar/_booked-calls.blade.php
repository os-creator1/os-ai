{{--
    "Booked calls" — every call of THIS Location across all dates, below the week/day grid.

    The grid answers "what is on this week"; this answers "what have I booked". It is deliberately independent of the
    grid: no value of the visible range is read to build it, and the section router carries the live panel (state, filters,
    paging, open drawer) across grid navigation instead of re-rendering it (see _booked-calls-script.blade.php). The ONE
    intended link is "Show in calendar" in a call's drawer, which moves the grid to that call's week.

    The first page is rendered here, server-side, so the list is readable before (or without) the script. Tabs, filters,
    Show more and the post-change refresh are answered by BookedCallsController from the same presenter.
--}}
@php
    $bookedScope = [$workspace->uid, $business->uid, $location->uid];
    $bcTabs = ['upcoming' => 'Upcoming', 'past' => 'Past', 'cancelled' => 'Cancelled', 'all' => 'All'];
    // The panel's starting state for the script. Only the Location's own data; no grid range is read.
    $bcInit = [
        'counts' => $bookedCounts,
        'tab' => $booked['tab'],
        'cursor' => $booked['next_cursor'],
        'lastGroup' => $booked['last_group'],
        'shown' => $booked['shown'],
        'staff' => $bookedStaff,
        'timezone' => $timezone,
        'timezoneLabel' => $bookedTimezoneLabel,
    ];
@endphp
<div class="bc-wrap" data-booked-calls-slot>
    <section class="bc" id="booked-calls" data-booked-calls data-location="{{ $location->uid }}" aria-labelledby="bc-title"
             data-endpoint="{{ route('customer.workspaces.businesses.calendar.booked-calls', $bookedScope) }}"
             data-slots-url="{{ route('customer.workspaces.businesses.calendar.appointments.slots', $bookedScope) }}">
        <script type="application/json" data-bc-init>@json($bcInit, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS)</script>

        <div class="bc-head">
            <div class="bc-head__row">
                <div>
                    <h2 id="bc-title" class="bc-title">Booked calls</h2>
                    <p class="bc-sub" data-role="booked-calls-scope">Every call booked at <strong data-role="booked-calls-location">{{ $location->name ?: 'this location' }}</strong>, not only the week above. Times in {{ $bookedTimezoneLabel }}.</p>
                </div>
                <button type="button" class="bc-pill is-warn bc-needs" data-bc-tab="past" data-role="booked-calls-needs-outcome" @if ($bookedCounts['needs_outcome'] < 1) hidden @endif>
                    <span data-bc-needs-count>{{ $bookedCounts['needs_outcome'] }}</span>
                    <span data-bc-needs-label>past {{ $bookedCounts['needs_outcome'] === 1 ? 'call needs' : 'calls need' }} an outcome</span>
                </button>
            </div>

            <div class="bc-filters">
                <div class="bc-seg" role="group" aria-label="Show calls">
                    @foreach ($bcTabs as $key => $label)
                        <button type="button" data-bc-tab="{{ $key }}" aria-pressed="{{ $booked['tab'] === $key ? 'true' : 'false' }}" class="{{ $booked['tab'] === $key ? 'is-on' : '' }}">
                            {{ $label }} <span data-bc-count="{{ $key }}">{{ $bookedCounts[$key] }}</span>
                        </button>
                    @endforeach
                </div>
                <div class="bc-fields">
                    <input class="bc-inp" type="search" data-bc-q placeholder="Search name, company or call type" aria-label="Search calls" autocomplete="off" maxlength="100">
                    <select class="bc-inp" data-bc-type aria-label="Call type">
                        <option value="all">All call types</option>
                        @foreach ($bookedOptions['types'] as $type)
                            <option value="{{ $type['uid'] }}">{{ $type['name'] }}</option>
                        @endforeach
                    </select>
                    <select class="bc-inp" data-bc-staff aria-label="Team member">
                        <option value="all">Everyone</option>
                        @foreach ($bookedOptions['staff'] as $member)
                            <option value="{{ $member['id'] }}">{{ $member['name'] }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        <div class="bc-list" data-bc-list data-role="booked-calls-list" aria-live="polite">
            @include('customer.business.calendar._booked-calls-rows', ['page' => $booked, 'append' => false, 'scope' => $bookedScope])
        </div>
        <div data-bc-footer>
            @include('customer.business.calendar._booked-calls-footer', ['page' => $booked])
        </div>
    </section>
</div>
