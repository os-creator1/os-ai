@extends('layouts/contentLayoutMaster')

{{-- A business managing its own Google Business Profile: the same engine and screen an agency uses for a client. --}}

@section('title', 'Google automation')

@php
    $post = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.gbp-automation.'.$name, array_merge([$agencyWorkspace->uid, $business->uid], $extra));
@endphp

@section('content')
@include('customer.agency.seo._styles')
<style>.mgseo select.in,.mgseo input.in{max-width:100%}.mgseo form label{max-width:100%;min-width:0}</style>
<section class="mgseo" data-page="gbp-automation">
    <div class="ph">
        <div><h1>Google automation</h1><div class="mut">Posts, replies and profile upkeep for {{ $business->name }}.</div></div>
        @if($enrolled)
            <form method="POST" action="{{ $post('pause') }}">@csrf<input type="hidden" name="pause" value="{{ $paused ? 0 : 1 }}">
                <button class="btn {{ $paused ? 'p' : 'd' }}">{{ $paused ? 'Resume automation' : 'Pause automation' }}</button></form>
        @endif
        <a class="btn" href="{{ route('customer.workspaces.businesses.gbp-queue.index', [$agencyWorkspace->uid, $business->uid]) }}">Publishing queue</a>
    </div>
    @if(session('message'))<div class="banner {{ ['success' => 'g', 'error' => 'r'][session('status')] ?? 'b' }}" role="status"><span>{{ session('message') }}</span></div>@endif
    @if($errors->any())<div class="banner r" role="alert"><span>{{ $errors->first() }}</span></div>@endif

    @if(! $available)
        <div class="banner a"><span>Your agency manages this Google profile, so these settings are with them. You can still stop automatic publishing from the publishing queue.</span></div>
    @elseif(! $enrolled)
        <form method="POST" action="{{ $post('settings') }}" class="card">@csrf
            <div class="ch"><h2>Turn it on</h2></div>
            <div class="pad">
                <label>Mode <select class="in" name="mode">
                    <option value="assisted">{{ \App\Library\GbpAutopilot\GbpSettings::MODES['assisted'] }}</option>
                    <option value="manual">{{ \App\Library\GbpAutopilot\GbpSettings::MODES['manual'] }}</option></select></label>
                @include('customer.agency.seo._gbp-preferences', ['values' => \App\Library\GbpAutopilot\GbpSettings::DEFAULTS])
                <p class="note">Nothing is sent to Google without your approval. Autopilot can be authorized after this.</p>
                <button class="btn p">Turn on</button>
            </div>
        </form>
    @else
        <div class="card" data-section="approvals"><div class="ch"><h2>Waiting for your approval</h2></div>
            @if($tasks->isEmpty())
                <div class="empty">Nothing is waiting.</div>
            @else
                <div class="list">@foreach($tasks as $task)
                    <div class="pad" data-task="{{ $task->uid }}">
                        <b>{{ $task->title }}</b>
                        <div class="cmp">
                            <div><small>Now</small>{{ is_array($task->current_value['v'] ?? null) ? implode('; ', array_map(fn ($v) => is_scalar($v) ? $v : json_encode($v), $task->current_value['v'])) : ($task->current_value['v'] ?? '—') }}</div>
                            <div class="new"><small>Proposed</small>{{ is_array($task->proposed_value['v'] ?? null) ? implode('; ', array_map(fn ($v) => is_scalar($v) ? $v : json_encode($v), $task->proposed_value['v'])) : ($task->proposed_value['v'] ?? '—') }}</div>
                        </div>
                        <div class="mgrow" style="margin-top:8px">
                            <form method="POST" action="{{ $post('approve', [$task->uid]) }}">@csrf<input type="hidden" name="token" value="{{ $task->token() }}"><button class="btn s p">Approve</button></form>
                            <form method="POST" action="{{ $post('reject', [$task->uid]) }}">@csrf<button class="btn s q">Reject</button></form>
                        </div>
                    </div>
                @endforeach</div>
            @endif
        </div>

        @include('customer.gbp._profile', ['self' => true, 'post' => $post])

        <div class="card" data-section="report"><div class="ch"><h2>Performance on Google</h2></div>
            <div class="pad">
                @if($report === null)
                    <a class="btn s" href="{{ $post('show') }}?report=1">Load last month's figures from Google</a>
                @else
                    @include('customer.agency._report-google', ['gbp' => $report])
                @endif
            </div>
        </div>
    @endif
</section>
@include('customer.agency.seo._script')
@endsection
