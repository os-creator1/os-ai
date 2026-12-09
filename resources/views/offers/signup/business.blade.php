@extends('offers._shell')

{{-- PRIVATE OFFER SIGNUP — STEP 2 OF 2 · BUSINESS. Next: the offer itself (claim), where the card is added. --}}
@section('title', $isAgency ? __('Tell us about your agency') : __('Tell us about your business'))
@section('heading', $isAgency ? __('Tell us about your agency.') : __('Tell us about your business.'))
@section('gift-caption')
    <b>{{ __('Almost open.') }}</b>
    <span>{{ __('Tell us about your booth and it’s yours.') }}</span>
@endsection

@section('progress')
    @include('offers.signup._progress', ['step' => 2, 'label' => $isAgency ? __('Agency') : __('Business')])
@endsection

@php
    $offerings = [
        'photo_booth' => __('Photo booth rentals'),
        '360_booth' => __('360 booth'),
        'mirror_booth' => __('Mirror booth'),
        'other' => __('Other'),
    ];
    // Redisplay: a saved booth-type industry shows the first chip, "other" shows Other.
    $savedIndustry = old('industry', $business['industry'] ?? 'photo_booth_service');
    $selectedOffering = old('offering', $savedIndustry === 'other' ? 'other' : 'photo_booth');
@endphp

@section('offer-body')
    @include('offers.signup._plan-row', ['plan' => $plan])

    <form method="POST" action="{{ route('register.business.store') }}" class="pof-form pof-actions" style="gap:16px" novalidate data-role="offer-signup-business-form">
        @csrf
        <div class="pof-field">
            <label for="business_name">{{ $isAgency ? __('Agency name') : __('Business name') }}</label>
            <input id="business_name" name="business_name" type="text" class="pof-input @error('business_name') is-invalid @enderror"
                   value="{{ old('business_name', $business['business_name'] ?? '') }}" required autofocus autocomplete="organization">
            <p class="pof-hint">{{ __('Shown on your website and to customers.') }}</p>
            @error('business_name') <p class="pof-field-error">{{ $message }}</p> @enderror
        </div>

        @unless ($isAgency)
            <fieldset class="pof-field" style="border:0;margin:0;padding:0">
                <legend class="pof-legend" style="padding:0;margin-bottom:7px">{{ __('What do you offer?') }}</legend>
                <div class="pof-chips">
                    @foreach ($offerings as $value => $label)
                        <label class="pof-chip">
                            <input type="radio" name="offering" value="{{ $value }}" @checked($selectedOffering === $value) required>
                            <span>
                                <svg class="pof-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                                {{ $label }}
                            </span>
                        </label>
                    @endforeach
                </div>
                @error('offering') <p class="pof-field-error">{{ $message }}</p> @enderror
                @error('industry') <p class="pof-field-error">{{ $message }}</p> @enderror
            </fieldset>
        @endunless

        <div class="pof-two">
            <div class="pof-field">
                <label for="country_code">{{ __('Country') }}</label>
                <select id="country_code" name="country_code" class="pof-input @error('country_code') is-invalid @enderror" required>
                    <option value="">{{ __('Choose a country') }}</option>
                    @foreach ($countries as $code => $label)
                        <option value="{{ $code }}" @selected(old('country_code', $business['country_code'] ?? 'US') === $code)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('country_code') <p class="pof-field-error">{{ $message }}</p> @enderror
            </div>
            <div class="pof-field">
                <label for="timezone">{{ __('Time zone') }}</label>
                <select id="timezone" name="timezone" class="pof-input @error('timezone') is-invalid @enderror" required data-timezone-select
                        data-old="{{ old('timezone', $business['timezone'] ?? '') }}" data-default="{{ config('app.timezone') }}">
                    <option value="">{{ __('Choose a timezone') }}</option>
                    @foreach ($timezones as $identifier)
                        <option value="{{ $identifier }}" @selected(old('timezone', $business['timezone'] ?? config('app.timezone')) === $identifier)>{{ $identifier }}</option>
                    @endforeach
                </select>
                @error('timezone') <p class="pof-field-error">{{ $message }}</p> @enderror
            </div>
        </div>
        <p class="pof-hint pof-hint-ok" data-role="timezone-detected" hidden>
            <svg class="pof-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
            {{ __('Detected from your browser. Bookings use this time zone.') }}
        </p>

        <button type="submit" class="pof-btn pof-btn-primary" data-role="offer-signup-continue">
            {{ __('Continue') }}
            <svg class="pof-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </button>
    </form>

    <a class="pof-link" href="{{ route('register.account', ['manual' => 1]) }}" data-role="offer-signup-back">
        <svg class="pof-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>
        {{ __('Back') }}
    </a>
@endsection

@push('scripts')
    <script>
        // Prefer the browser's own time zone on a first visit only, and only when it is one of the offered options.
        (function () {
            var select = document.querySelector('[data-timezone-select]');
            if (! select || select.getAttribute('data-old')) { return; }
            try {
                var detected = Intl.DateTimeFormat().resolvedOptions().timeZone;
                var exists = detected && Array.prototype.some.call(select.options, function (o) { return o.value === detected; });
                if (exists) {
                    select.value = detected;
                    var note = document.querySelector('[data-role="timezone-detected"]');
                    if (note) { note.hidden = false; }
                }
            } catch (error) { /* the server-rendered default stands */ }
        })();
    </script>
@endpush
