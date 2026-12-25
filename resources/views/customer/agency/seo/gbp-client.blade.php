@extends('customer.agency.seo._layout')
@section('seo-page', 'gbp-client')
@section('seo-title', $business->name)
@section('seo-sub', 'Google Business Profile: permissions, health, changes and publishing.')
@section('seo-actions')
    <form method="POST" action="{{ route('customer.workspaces.agency.seo.client.settings', [$agencyWorkspace->uid, $business->uid]) }}">@csrf<input type="hidden" name="pause" value="{{ $paused ? 0 : 1 }}">
        <button class="btn {{ $paused ? 'p' : 'd' }}">{{ $paused ? 'Resume this client' : 'Pause this client' }}</button></form>
@endsection
@section('seo')
    <div><a href="{{ route('customer.workspaces.agency.seo.gbp', [$agencyWorkspace->uid]) }}">← All Google profiles</a></div>
    <div class="card"><div class="ch"><h2>Needs attention</h2></div>
        @if($issues === [])<div class="empty">Nothing right now.</div>@else
            <div class="list">@foreach($issues as $issue)<div class="chk"><span class="sp">{{ $issue['text'] }}<br><span class="mut sm">{{ $issue['fix'] }}</span></span>
                @if($issue['severity'] === 'blocking')<span class="pill r">Blocking</span>@endif</div>@endforeach</div>
        @endif
    </div>
    <div class="card"><div class="ch"><h2>Activity</h2></div>
        <div class="pad note">Next scheduled post: {{ $nextPost ? \Illuminate\Support\Carbon::parse($nextPost->scheduled_for)->format('D j M') : 'none' }}.</div>
        @if($timeline->isEmpty())<div class="empty">Nothing has happened yet.</div>@else
            <div class="list">@foreach($timeline as $entry)<div class="chk"><span class="sp">{{ $entry->message }}</span><span class="mut sm">{{ $entry->occurred_at?->format('M j, H:i') }}</span></div>@endforeach</div>
        @endif
    </div>
    @include('customer.gbp._profile', ['self' => false,
        'post' => fn (string $name, array $extra = []) => route('customer.workspaces.agency.seo.gbp.'.$name, array_merge([$agencyWorkspace->uid, $business->uid], $extra))])
@endsection
