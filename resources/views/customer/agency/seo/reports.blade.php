@extends('customer.agency.seo._layout')
@section('seo-page', 'reports')
@section('seo-title', 'Reports')
@section('seo-sub', 'White-label monthly reports. Nothing is sent without you.')
@section('seo-actions')
    <form method="GET"><input class="in" type="month" name="month" value="{{ $month }}" max="{{ now()->format('Y-m') }}" aria-label="Month" onchange="this.form.submit()"></form>
@endsection
@section('seo')
<div class="card"><div class="list">
    @forelse($clients as $id => $c)
        @php $report = $reports->get($id); $url = route('customer.workspaces.agency.seo.report', [$agencyWorkspace->uid, $c['business']->uid, 'month' => $month]); @endphp
        <div class="pad" data-report-row="{{ $c['business']->uid }}">
            <div class="mgrow">
                @include('customer.agency.seo._avatar', ['business' => $c['business']])
                <span class="sp"><b>{{ $c['business']->name }}</b><br><span class="mut sm">{{ $report ? 'Prepared '.$report->updated_at->format('M j').($report->share_expires_at ? ' · link valid to '.$report->share_expires_at->format('M j') : '') : 'Not prepared for this month' }}</span></span>
                <a class="btn s" href="{{ $url }}">Preview and PDF</a>
                <form method="POST" action="{{ route('customer.workspaces.agency.seo.client.report', [$agencyWorkspace->uid, $c['business']->uid]) }}">@csrf<input type="hidden" name="month" value="{{ $month }}"><button class="btn s">{{ $report ? 'Refresh' : 'Prepare' }}</button></form>
                @if($report)<form method="POST" action="{{ route('customer.workspaces.agency.seo.client.share', [$agencyWorkspace->uid, $c['business']->uid]) }}">@csrf<input type="hidden" name="month" value="{{ $month }}"><button class="btn s">New share link</button></form>@endif
            </div>
            @if(session('share_business') === $c['business']->uid)
                @php $body = ($report->data['summary'] ?? '')."\n\nFull report: ".session('share_url'); @endphp
                <div class="banner g" style="margin-top:8px"><span><input class="in" style="width:100%" readonly value="{{ session('share_url') }}" aria-label="Share link" onfocus="this.select()"></span>
                    <a class="btn s" href="mailto:?subject={{ rawurlencode($c['business']->name.' SEO report, '.($report->data['month_label'] ?? $month)) }}&body={{ rawurlencode($body) }}">Open email draft</a></div>
            @endif
        </div>
    @empty
        <div class="empty"><div class="mut">No clients yet.</div></div>
    @endforelse
</div></div>
@endsection
