{{-- One task in full: what, why, before and after, cost, and only the actions that are valid for its status. --}}
@php
    use App\Library\AgencySeo\TaskStatus;
    $rule = \App\Library\AgencySeo\Rulebook::get($task->rule_id);
    $show = fn ($v) => $v === null ? null : (is_array($v) ? array_values(array_map('strval', $v)) : [(string) $v]);
    $current = $show($task->current_value['v'] ?? null);
    $proposed = $show($task->proposed_value['v'] ?? null);
    $act = fn (string $action) => route('customer.workspaces.agency.seo.tasks.act', [$agencyWorkspace->uid, $task->uid, $action]);
    $field = $task->payload['field'] ?? null;
    $isSerp = in_array($task->action_type, ['website_meta', 'static_patch', 'site_meta'], true);
    $handling = \App\Library\AgencySeo\Handling::of($task);
    $previewable = $task->action_type === 'site_meta' || ($task->action_type === 'content' && ($task->payload['type'] ?? '') !== 'gbp_post');
    $manual = in_array($task->action_type, ['manual', 'manual_public'], true);
@endphp
<div class="mgrow">
    @include('customer.agency.seo._avatar', ['business' => $task->business])
    <div class="sp"><h2>{{ $task->title }}</h2><div class="mut sm">{{ $task->business->name }} · {{ ucfirst($task->priority) }} priority</div></div>
    @include('customer.agency.seo._status', ['status' => $task->status])
</div>
<div class="sm"><span class="pill {{ ['done' => 'g', 'approval' => 'b', 'credentials' => 'a', 'manual' => 'a', 'closed' => ''][$handling] }}" data-handling="{{ $handling }}">{{ \App\Library\AgencySeo\Handling::LABELS[$handling] }}</span></div>
@if($task->failure_reason)
    <div class="banner {{ $task->status === TaskStatus::Failed ? 'r' : 'b' }}"><span>{{ $task->failure_reason }}</span></div>
@endif
<div class="why">
    <div><h3>Why</h3>{{ $task->reason }}</div>
    <div><h3>Expected benefit</h3>{{ $task->expected_benefit }} <span class="note">No ranking is promised.</span></div>
</div>
@if($current || $proposed)
    <div class="cmp">
        <div><small>CURRENT</small>@forelse($current ?? [] as $line)<div>{{ $line }}</div>@empty<div class="mut">—</div>@endforelse</div>
        <div class="new"><small>PROPOSED{{ $task->edited ? ' · EDITED' : '' }}</small>@forelse($proposed ?? [] as $line)<div>{{ $line }}</div>@empty<div class="mut">—</div>@endforelse</div>
    </div>
@endif
@if($isSerp && $proposed)
    <div class="serp" aria-label="Search result preview">
        <div class="u">{{ parse_url((string) ($task->business->website_url ?? ''), PHP_URL_HOST) ?: $task->business->name }} {{ $task->payload['path'] ?? '/'.($task->payload['slug'] === 'home' ? '' : $task->payload['slug']) }}</div>
        <div class="t">{{ $field === 'seo_title' || $field === 'title' ? $proposed[0] : $task->business->name }}</div>
        <div class="d">{{ $field === 'seo_title' || $field === 'title' ? 'Description unchanged.' : $proposed[0] }}</div>
    </div>
@endif
<div class="sm">
    @foreach($task->evidence ?? [] as $line)<div class="mut">• {{ $line }}</div>@endforeach
    <div class="mut">• Risk: {{ $task->risk }}</div>
    <div class="mut">• Rule {{ $task->rule_id }}@if($rule) · <a href="{{ $rule['source'] }}" target="_blank" rel="noopener noreferrer"><u>source</u></a> ({{ str_replace('_', ' ', $rule['authority']) }}, {{ $rule['confidence'] }} confidence)@endif</div>
    @if($task->cost_micros > 0)
        <div class="banner a"><span><b>{{ \App\Library\AgencySeo\AgencyBudget::money($task->cost_micros) }}{{ $task->recurring_cost ? ' per month, recurring' : ' one time' }}</b> (estimated provider cost).@if(! ($maySpend ?? false)) Only the agency owner can approve it.@endif</span></div>
    @endif
</div>
<div class="acts">
    <button type="button" class="btn q s backq">← Back to list</button>
    @if($previewable && $task->status === TaskStatus::AwaitingApproval)
        <a class="btn" href="{{ route('customer.workspaces.agency.seo.tasks.preview', [$agencyWorkspace->uid, $task->uid]) }}" target="_blank" rel="noopener">Preview on site</a>
    @endif
    @if($task->status === TaskStatus::AwaitingApproval)
        <form method="POST" action="{{ $act('approve') }}">@csrf<input type="hidden" name="token" value="{{ $task->token() }}">
            <button class="btn p" data-key-a @disabled($task->cost_micros > 0 && ! ($maySpend ?? false))>Approve<span class="kbd">A</span></button></form>
    @endif
    @if($task->status === TaskStatus::Blocked)
        @if($task->manual_url)<a class="btn p" href="{{ $task->manual_url }}" @if(! str_starts_with($task->manual_url, url('/'))) target="_blank" rel="noopener noreferrer" @endif>Open where to do it</a>@endif
        @if($task->action_type === 'static_patch' && $task->executed_at)
            <a class="btn p" href="{{ route('customer.workspaces.agency.seo.patch', [$agencyWorkspace->uid, $task->business->uid]) }}">Download site patch</a>
        @elseif($manual || ($task->payload['manual'] ?? false))
            <form method="POST" action="{{ $act('done') }}">@csrf<button class="btn">Mark as done</button></form>
        @endif
    @endif
    @if($task->status === TaskStatus::Failed || ($task->status === TaskStatus::Blocked && ($task->payload['retry'] ?? false)))
        <form method="POST" action="{{ $act('retry') }}">@csrf<button class="btn p">Review again</button></form>
    @endif
    @if(in_array($task->status, [TaskStatus::AwaitingApproval, TaskStatus::Blocked], true))
        <form method="POST" action="{{ $act('snooze') }}" class="mgrow">@csrf
            <select name="days" class="in" aria-label="Snooze for"><option value="7">1 week</option><option value="30">1 month</option><option value="90">3 months</option></select>
            <button class="btn" data-key-s>Snooze<span class="kbd">S</span></button></form>
        <form method="POST" action="{{ $act('reject') }}" class="mgrow">@csrf
            <input class="in" name="reason" maxlength="200" placeholder="Reason (optional)" aria-label="Rejection reason">
            <button class="btn d" data-key-r>Reject<span class="kbd">R</span></button></form>
    @endif
    @if($task->rollback && in_array($task->status, [TaskStatus::Completed, TaskStatus::Verified, TaskStatus::Blocked], true))
        <form method="POST" action="{{ $act('rollback') }}" onsubmit="return confirm('Undo this change?')">@csrf<button class="btn d">Roll back</button></form>
    @endif
</div>
@if($task->status === TaskStatus::AwaitingApproval && $task->editable())
    <details>
        <summary class="btn s">Edit the text</summary>
        <form method="POST" action="{{ $act('edit') }}">@csrf
            <textarea class="in" name="value" rows="{{ $task->action_type === 'content' ? 12 : 3 }}" aria-label="Proposed text" data-key-e>{{ $proposed[0] ?? '' }}</textarea>
            <button class="btn s" style="margin-top:8px">Save</button>
        </form>
    </details>
@endif
