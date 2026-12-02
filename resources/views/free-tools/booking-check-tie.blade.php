@extends('free-tools.layout')

@section('content')
<form class="dg" method="post" action="{{ $ft->url('booking-check') }}">
@csrf
@foreach ($answers as $i => $value)<input type="hidden" name="a[{{ $i }}]" value="{{ $value }}">@endforeach
<input type="hidden" name="focus" value="{{ $focus }}">
<input type="hidden" name="story" value="{{ $story }}">
<fieldset class="q" style="border:1px solid #E9E2DC;margin:0">
    <legend class="sr">One more question: {{ $tiebreaker['question'] }}</legend>
    <span class="qn" aria-hidden="true">One more question</span>
    <h3 aria-hidden="true">{{ $tiebreaker['question'] }}</h3>
    <p class="cap">Your answers point two ways. This decides which fix comes first.</p>
    @foreach ($tiebreaker['options'] as $o => $option)
        <label class="opt"><input class="opt-in" type="radio" name="tie" value="{{ $o }}" required><span class="rd"></span><span>{{ $option }}</span></label>
    @endforeach
</fieldset>
<button class="btnx" type="submit">Show me what to fix first</button>
<a class="btnl" href="{{ $ft->url('booking-check') }}">Change my answers</a>
</form>
@endsection
