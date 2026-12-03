@extends('free-tools.layout')

@php
    $ads = $type === \App\Models\FreeToolRequest::TYPE_GOOGLE_ADS;
    $err = fn (string $field) => $errors[$field][0] ?? null;
@endphp

@section('content')
<div class="rq">
<div style="display:flex;flex-direction:column;gap:18px">
    <span class="kind k-m">Prepared by Matt · free · sent by email</span>
    <span class="eyebrow">{{ $config['label'] }}</span>
    @if ($ads)
        <h1 style="font-size:46px">Already running Google Ads?</h1>
        <p class="lead">Send Matt a report from your own account. He reviews it by hand and tells you what to keep, what to cut, and what to fix first. This review is only for owners who already run ads.</p>
    @else
        <h1 style="font-size:46px">Can a planner find your booth?</h1>
        <p class="lead">Matt searches the way a planner would for one event type in one city, then looks at the booking page that should win that search.</p>
    @endif
    <div class="pcard"><b>What your review will include</b>
        @foreach ($ads
            ? [['Search terms', 'Which searches you paid for, and which ones match the events you want.'], ['Spend and recorded conversions', 'Whether inquiries and deposits are actually being recorded.'], ['One change to make first', 'A specific, practical next step.']]
            : [['The search, as a planner sees it', 'For example “corporate photo booth Austin”: who shows up, and whether you do.'], ['Your booking page against that search', 'Does it name the event, the area, and make checking a date easy?'], ['One specific change to try', 'Something you can do yourself, with or without us.']] as $i => [$head, $text])
            <div style="display:flex;gap:12px;align-items:flex-start"><span class="num">{{ $i + 1 }}</span><span><b>{{ $head }}</b><br><span style="color:#4A4340">{{ $text }}</span></span></div>
        @endforeach
        <span class="note">This shows the structure of the review, not a real result. Matt fills it in for your business.</span>
    </div>
    @if ($ads)
    <div class="pcard"><b>How to export your report</b>
        @foreach ([['Open Google Ads', 'Go to Insights and reports, then Search terms.'], ['Pick the last 30 days', 'Include cost and conversions columns.'], ['Download as CSV', 'Matt will ask you to send it once he has your request.']] as $i => [$head, $text])
            <div style="display:flex;gap:12px;align-items:flex-start"><span class="num">{{ $i + 1 }}</span><span><b>{{ $head }}</b><br><span style="color:#4A4340">{{ $text }}</span></span></div>
        @endforeach
    </div>
    @endif
</div>

<div class="form" id="request">
@if ($saved)
    <b style="font-size:22px" data-saved="{{ $type }}">Request received.</b>
    @if ($ads)
        <p class="cap">Your request is saved. A person on the MotionGrove team will email you{{ $savedEmail ? ' at '.$savedEmail : '' }} to ask for your report. Reply to that email with it attached, and they will review it by hand and email you what they find. We don't send an automatic confirmation email, and there is no set delivery time.</p>
    @else
        <p class="cap">Your request is saved. A person on the MotionGrove team will look at your search and page by hand and email the review to you{{ $savedEmail ? ' at '.$savedEmail : '' }}. We don't send an automatic confirmation email, and because a person prepares it, there is no set delivery time.</p>
    @endif
    <div style="display:flex;flex-direction:column;gap:10px"><b>While you wait</b>
        <a href="{{ $checkUrl }}" style="font-weight:700">Take the instant booking check →</a>
        @if ($bookUrl)<a class="btn" href="{{ $bookUrl }}" style="font-weight:700">Or go through it live with Matt →</a>@endif
    </div>
@else
    <form method="post" action="{{ $action }}" style="display:flex;flex-direction:column;gap:14px" novalidate>
    @csrf
    <b style="font-size:20px">Request your review</b>
    @if ($err('form'))<div class="err" role="alert">{{ $err('form') }}</div>@elseif (! empty($errors))<div class="err" role="alert">Please check the highlighted details.</div>@endif
    <div class="hp" aria-hidden="true"><label>Leave this empty <input type="text" name="{{ $honeypot }}" tabindex="-1" autocomplete="off"></label></div>
    @php
        $fields = $ads
            ? [['name', 'Your name', 'text', 'Jordan', true], ['email', 'Email', 'email', 'you@yourbooth.com', true], ['site', 'Website', 'text', 'https://yourbooth.com', true], ['spend', 'Rough monthly ad spend (optional)', 'text', 'e.g. $500', false]]
            : [['name', 'Your name', 'text', 'Jordan', true], ['email', 'Email', 'email', 'you@yourbooth.com', true], ['city', 'City you want bookings in', 'text', 'Austin, TX', true], ['event', 'Event type you want more of', 'text', 'Weekday corporate events', true], ['page', 'Booking page to review', 'text', 'https://yourbooth.com/corporate', true]];
    @endphp
    @foreach ($fields as [$name, $label, $inputType, $placeholder, $required])
        <label style="display:flex;flex-direction:column;gap:6px"><span class="lbl2">{{ $label }}</span>
            <input class="inp2" type="{{ $inputType }}" name="{{ $name }}" value="{{ $old[$name] ?? '' }}" placeholder="{{ $placeholder }}" maxlength="300" @if ($required) required @endif @if ($err($name)) aria-invalid="true" @endif>
            @if ($err($name))<span style="font-size:14px;color:#8F3B35">{{ $err($name) }}</span>@endif
        </label>
    @endforeach
    <button class="btnx" type="submit">Request {{ $ads ? 'an ads' : 'a local search' }} review</button>
    <span class="note">We use these details only to prepare and send your review.</span>
    </form>
@endif
</div>
</div>
@endsection
