{{-- Show more / "N calls shown" for the Booked calls list. `remaining` is counted over the full matching set. --}}
@if ($page['shown'] > 0 || $page['total'] > 0)
    @if ($page['remaining'] > 0)
        <div class="bc-more"><button type="button" class="bc-btn is-ghost" data-bc-more data-cursor="{{ $page['next_cursor'] }}">Show more ({{ $page['remaining'] }} left)</button></div>
    @else
        <div class="bc-more bc-sub" data-role="booked-calls-total">{{ $page['total'] }} {{ $page['total'] === 1 ? 'call' : 'calls' }} shown</div>
    @endif
@endif
