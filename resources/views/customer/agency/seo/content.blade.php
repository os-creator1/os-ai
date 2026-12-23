@extends('customer.agency.seo._layout')
@section('seo-page', 'content')
@section('seo-title', 'Content')
@section('seo-sub', 'Google posts, photos, replies and articles.')
@section('seo-actions')
    <div class="seg"><a class="{{ $listView ? '' : 'on' }}" href="{{ route('customer.workspaces.agency.seo.content', [$agencyWorkspace->uid]) }}">Calendar</a><a class="{{ $listView ? 'on' : '' }}" href="{{ route('customer.workspaces.agency.seo.content', [$agencyWorkspace->uid, 'view' => 'list']) }}">List</a></div>
@endsection
@section('seo')
@php $name = fn ($id) => $clients->get($id)['business']->name ?? ''; $approvals = route('customer.workspaces.agency.seo.approvals', [$agencyWorkspace->uid]); @endphp
@if(! $listView)
    <div class="card" style="overflow:hidden">
        <div class="cal">
            @foreach(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $d)<div class="hd">{{ $d }}</div>@endforeach
            @for($i = 0; $i < 35; $i++)
                @php $day = $calendarStart->copy()->addDays($i); $onDay = $items->filter(fn ($it) => $it['date']->isSameDay($day)); @endphp
                <div><span class="dn">{{ $day->format($day->day === 1 || $i === 0 ? 'M j' : 'j') }}</span>
                    @foreach($onDay->take(4) as $it)<span class="ci {{ $it['type'] }}" title="{{ $name($it['business_id']) }} · {{ $it['label'] }} · {{ $it['status'] }}">{{ $it['label'] }}<span> · {{ $name($it['business_id']) }}</span></span>@endforeach
                    @if($onDay->count() > 4)<span class="note">+{{ $onDay->count() - 4 }} more</span>@endif
                </div>
            @endfor
        </div>
    </div>
    <div class="note">The calendar shows items that exist. Nothing is scheduled to Google or published without approval, and posting more often is not claimed to improve ranking.</div>
@else
    <div class="card"><div class="scroll"><table data-table="content">
        <thead><tr><th data-sort>Date</th><th data-sort>Client</th><th data-sort>Type</th><th>Text</th><th data-sort>Status</th></tr></thead>
        <tbody>@forelse($items as $it)
            <tr class="hov"><td data-v="{{ $it['date']->timestamp }}">{{ $it['date']->format('M j, Y') }}</td><td>{{ $name($it['business_id']) }}</td><td>{{ $it['label'] }}</td>
                <td style="max-width:380px;overflow:hidden;text-overflow:ellipsis">{{ \Illuminate\Support\Str::limit($it['title'], 90) }}</td><td><span class="pill {{ $it['status'] === 'Published' ? 'g' : ($it['status'] === 'Failed' ? 'r' : 'a') }}">{{ $it['status'] }}</span></td></tr>
        @empty<tr><td colspan="5"><div class="empty"><div class="mut">No content yet.</div></div></td></tr>@endforelse</tbody>
    </table></div></div>
@endif
<div class="card"><div class="ch"><h2>Waiting for you</h2></div><div class="list">
    @forelse($ideas as $t)<a class="chk" href="{{ $approvals }}#{{ $t->uid }}"><span class="sp">{{ $t->title }} <span class="mut">· {{ $t->business->name }}</span></span>@include('customer.agency.seo._status', ['status' => $t->status])</a>@empty<div class="empty"><div class="mut">No content ideas waiting.</div></div>@endforelse
</div></div>
@endsection
