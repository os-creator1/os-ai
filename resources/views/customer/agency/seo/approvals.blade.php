@extends('customer.agency.seo._layout')
@section('seo-page', 'approvals')
@section('seo-title', 'Approvals')
@section('seo-sub', 'Everything that needs you, for every client, in one place.')
@section('seo-actions')
    <div class="seg">
        <a class="{{ $history ? '' : 'on' }}" href="{{ route('customer.workspaces.agency.seo.approvals', [$agencyWorkspace->uid]) }}">Queue</a>
        <a class="{{ $history ? 'on' : '' }}" href="{{ route('customer.workspaces.agency.seo.approvals', [$agencyWorkspace->uid, 'view' => 'history']) }}">History</a>
    </div>
@endsection
@section('seo')
@if($tasks->isEmpty())
    <div class="card empty"><div class="e">✓</div><h2>{{ $history ? 'No history yet' : 'You are all caught up' }}</h2>
        <div class="mut">{{ $history ? 'Decided items appear here.' : 'New items appear here after the next audit.' }}</div></div>
@else
    <div class="mgrow">
        <div class="chips" role="group" aria-label="Filter">
            @foreach(['all' => 'All', 'high' => 'High priority', 'gbp' => 'Google profile', 'web' => 'Website', 'content' => 'Content & rankings', 'review' => 'Reviews', 'citation' => 'Listings', 'paid' => 'Paid'] as $key => $label)
                <button type="button" class="chip {{ $key === 'all' ? 'on' : '' }}" data-filter="{{ $key }}">{{ $label }}
                    <i>{{ $key === 'all' ? $tasks->count() : ($key === 'high' ? $tasks->whereIn('priority', ['high', 'critical'])->count() : $tasks->where('category', $key)->count()) }}</i></button>
            @endforeach
        </div>
        <span class="sp"></span>
        <select class="in" aria-label="How it is handled" data-handling-filter>
            <option value="">All kinds of handling</option>
            @foreach(\App\Library\AgencySeo\Handling::LABELS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
        </select>
        <input class="in" type="search" placeholder="Search" aria-label="Search the queue" data-queue-search>
        <select class="in" aria-label="Client" data-client-filter>
            <option value="">All clients</option>
            @foreach($clients as $c)<option value="{{ $c['business']->uid }}">{{ $c['business']->name }}</option>@endforeach
        </select>
        @unless($history)<button type="button" class="btn s" data-select-free title="Selects free items that change nothing public">Select safe free ones</button>@endunless
    </div>
    <div class="card aq">
        <div class="aql" role="list">
            @foreach($tasks as $task)
                <div class="ai" role="listitem" tabindex="0" data-item="{{ $task->uid }}" data-priority="{{ $task->priority }}" data-category="{{ $task->category }}" data-client="{{ $task->business->uid }}" data-handling="{{ \App\Library\AgencySeo\Handling::of($task) }}">
                    @if($task->status->value === 'awaiting_approval')
                        <input type="checkbox" class="cb" form="bulk-form" name="items[]" value="{{ $task->uid }}|{{ $task->token() }}" data-cost="{{ $task->cost_micros }}" data-public="{{ $task->public_change ? 1 : 0 }}" aria-label="Select {{ $task->title }} for {{ $task->business->name }}">
                    @else
                        <span></span>
                    @endif
                    <div><b>{{ $task->title }}</b>
                        <div class="m"><span>{{ $task->business->name }}</span>
                            @if(in_array($task->priority, ['high', 'critical'], true))<span class="pill r">{{ ucfirst($task->priority) }}</span>@endif
                            @if($task->cost_micros > 0)<span class="pill a">{{ \App\Library\AgencySeo\AgencyBudget::money($task->cost_micros) }}{{ $task->recurring_cost ? '/mo' : '' }}</span>@endif
                            @if($task->status->value !== 'awaiting_approval')@include('customer.agency.seo._status', ['status' => $task->status])@endif
                        </div></div>
                </div>
            @endforeach
            <div class="empty" data-none hidden><div class="mut">Nothing matches this filter.</div></div>
        </div>
        @foreach($tasks as $task)
            <div class="aqd" data-detail="{{ $task->uid }}" id="d-{{ $task->uid }}" hidden>@include('customer.agency.seo._task')</div>
        @endforeach
    </div>
    @unless($history)
        <form id="bulk-form" class="bulk" method="POST" action="{{ route('customer.workspaces.agency.seo.tasks.bulk', [$agencyWorkspace->uid]) }}" hidden>
            @csrf<b data-picked></b><span class="sp"></span>
            <button class="btn" name="do" value="reject">Reject</button>
            <button class="btn p" name="do" value="approve">Approve selected</button>
        </form>
    @endunless
    <div class="note hint">Keys: J and K move, A approve, R reject, S snooze, E edit.</div>
@endif
@endsection
