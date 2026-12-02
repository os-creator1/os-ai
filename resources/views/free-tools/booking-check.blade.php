@extends('free-tools.layout')

@section('content')
<form class="dg" method="post" action="{{ $ft->url('booking-check') }}" novalidate>
@csrf
<div style="display:flex;flex-direction:column;gap:12px">
    <span class="kind k-i">Free · instant result · no email needed</span>
    <h1 style="font-size:40px;line-height:1.08">What's getting in the way of more photo booth bookings?</h1>
    <p class="lead" style="font-size:18px">Answer five short questions about your photo booth business. You'll get our read on what to fix first and a free tool to help you do it.</p>
</div>
@if (! empty($errors))
    <div class="err" role="alert">@foreach ($errors as $error){{ $error }} @endforeach</div>
@endif
@foreach ($questions as $i => $q)
<fieldset class="q" style="border:1px solid #E9E2DC;margin:0">
    <legend class="sr">Question {{ $q['n'] }} of 5: {{ $q['text'] }}</legend>
    <span class="qn" aria-hidden="true">Question {{ $q['n'] }} of 5</span>
    <h3 aria-hidden="true">{{ $q['text'] }}</h3>
    @foreach ($q['options'] as $o => $option)
        <label class="opt{{ (string) ($old['a'][$i] ?? '') === (string) $o ? ' on' : '' }}">
            <input class="opt-in" type="radio" name="a[{{ $i }}]" value="{{ $o }}" @checked((string) ($old['a'][$i] ?? '') === (string) $o) required>
            <span class="rd"></span><span>{{ $option }}</span>
        </label>
    @endforeach
</fieldset>
@endforeach
<div class="q">
    <span class="qn">Question 5 of 5</span>
    <h3>Tell us about your business.</h3>
    <label style="display:flex;flex-direction:column;gap:6px"><span class="lbl2">Which kind of booking would you most like more of?</span>
        <input class="ta" type="text" name="focus" maxlength="240" value="{{ $old['focus'] }}" placeholder="For example, weekday corporate events in Austin."></label>
    <label style="display:flex;flex-direction:column;gap:6px"><span class="lbl2">Think of the last one you missed or turned down. What happened?</span>
        <textarea class="ta" name="story" rows="3" maxlength="1200" placeholder="For example, they asked for pricing on Friday, I was working a wedding, and I replied on Monday.">{{ $old['story'] }}</textarea></label>
</div>
<button class="btnx" type="submit">Show me what to fix first</button>
<span class="note">Your result appears right here. No email or call needed.</span>
</form>
@endsection
