@extends('layouts/contentLayoutMaster')

{{-- /new: the "New newsletter" popup rendered open over the page. Without JavaScript this is where every Create button lands. --}}
@section('title', 'New newsletter')

@section('page-style')
    <link rel="stylesheet" href="{{ asset('css/newsletters.css') }}">
@endsection

@section('content')
    @php $icon = fn (string $n) => new \Illuminate\Support\HtmlString('<svg class="nl-i" aria-hidden="true"><use href="#nl-i-' . $n . '"/></svg>'); @endphp
    <div class="nl" data-role="nl-page">
        @include('customer.Newsletters.partials.sprite')

        <div class="nl-head">
            <div class="nl-head__text">
                <h1>Newsletters</h1>
                <span class="nl-head__sub">Email your contacts: booking reminders, seasonal offers, updates.</span>
            </div>
            <span class="nl-btn nl-btn--primary" aria-hidden="true">{{ $icon('plus') }}New newsletter</span>
        </div>

        <div class="nl-stage">
            <div class="nl-card nl-stage__ghost" aria-hidden="true"></div>
            <div class="nl-scrim" aria-hidden="true"></div>
            @include('customer.Newsletters.partials.new-dialog', ['static' => true, 'preselect' => request('mode') === 'designed' ? 'designed' : 'simple'])
        </div>
    </div>
@endsection
