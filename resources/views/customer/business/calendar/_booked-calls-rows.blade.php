{{--
    The rows of the Booked calls list: date-group headers and one row per call, from the page BookedCallsPanel built.
    Rendered by the first paint (schedule.blade.php) and by BookedCallsController (tabs, filters, Show more, refresh), so
    both produce identical markup. `$append` is true for a "Show more" page, which continues the list instead of replacing it.

    Each row carries its whole drawer payload as JSON in `data-call`. It is built server-side from rows the actor's
    Location reach already admitted, and which actions it offers (`can`) follows the booking engine's own rules.
--}}
@php
    /** @var array<string, mixed> $page */
    $append = $append ?? false;
@endphp
@if ($page['shown'] === 0 && ! $append)
    <div class="bc-none" data-role="booked-calls-empty">
        @if ($page['filtering'])
            <h3>No calls match</h3>
            <p>Try another name or clear the filters.</p>
            <p class="bc-none__act"><button type="button" class="bc-btn is-ghost" data-bc-clear>Clear filters</button></p>
        @elseif ($page['tab'] === 'upcoming')
            <h3>No upcoming calls</h3>
            <p>Booked calls will appear here, whatever week they are in.</p>
            <p class="bc-none__act"><a class="bc-btn" href="{{ route('customer.workspaces.businesses.calendar.appointments.create', $scope) }}">Book a call</a></p>
        @else
            <h3>Nothing here yet</h3>
            <p>Booked calls will appear here, whatever week they are in.</p>
        @endif
    </div>
@else
    @foreach ($page['items'] as $item)
        @if ($item['kind'] === 'group')
            <div class="bc-group" data-group="{{ $item['key'] }}"><span>{{ $item['label'] }}</span><span>{{ $item['count'] }}</span></div>
        @else
            @php($call = $item['call'])
            <article class="bc-call" data-role="booked-call" data-uid="{{ $call['uid'] }}" data-bucket="{{ $call['bucket'] }}" data-status="{{ $call['status'] }}" data-group="{{ $call['group'] }}"
                     data-call="{{ json_encode($call, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
                <div class="bc-date {{ $call['bucket'] === 'upcoming' ? '' : 'is-old' }}" aria-hidden="true"><small>{{ $call['month'] }}</small><b>{{ $call['day'] }}</b></div>
                <div class="bc-time"><b>{{ $call['time'] }}</b><div class="bc-sub">{{ $call['weekday'] }} · {{ $call['minutes'] }} min</div></div>
                <div class="bc-who">
                    <button type="button" class="bc-name" data-bc-open aria-haspopup="dialog">{{ $call['contact']['name'] }}</button>
                    @if ($call['contact']['company'])
                        <div class="bc-sub">{{ $call['contact']['company'] }}</div>
                    @elseif ($call['contact']['name'] !== $call['contact']['phone'] && $call['contact']['phone'] !== '')
                        <div class="bc-sub">{{ $call['contact']['phone'] }}</div>
                    @endif
                </div>
                <div class="bc-type">{{ $call['type']['name'] }}<div class="bc-sub">{{ $call['where'] }}@if ($call['staff']) · with {{ $call['staff']['name'] }}@endif</div></div>
                <div class="bc-status"><span class="bc-pill is-{{ $call['pill']['tone'] }}">{{ $call['pill']['label'] }}</span></div>
                <div class="bc-act">
                    @if ($call['join_url'])
                        <a class="bc-btn {{ $call['date'] === now($page['timezone'])->toDateString() ? '' : 'is-ghost' }}" href="{{ $call['join_url'] }}" target="_blank" rel="noopener noreferrer" data-bc-join>Join call</a>
                    @elseif ($call['needs_outcome'])
                        <button type="button" class="bc-btn is-ghost" data-bc-open>Add outcome</button>
                    @else
                        <button type="button" class="bc-btn is-plain" data-bc-open>Details</button>
                    @endif
                </div>
            </article>
        @endif
    @endforeach
@endif
