@extends('offers._shell')

{{--
    PRIVATE OFFER SIGNUP — STEP 1 OF 2 · ACCOUNT, in the offer's own gift shell.

    The order for someone arriving from an offer link is:
      create account -> business -> claim the offer (card on Stripe) -> verify email.
    Email verification deliberately comes AFTER the payment method, never before.
--}}
@section('title', __('Create your account'))
@section('heading', __('Create your account to open your offer.'))
@section('gift-caption')
    <b>{{ __('Your offer is waiting.') }}</b>
    <span>{{ __('Create your account to open it.') }}</span>
@endsection

@section('progress')
    @include('offers.signup._progress', ['step' => 1, 'label' => __('Account')])
@endsection

@section('offer-body')
    @include('offers.signup._plan-row', ['plan' => $plan])

    @if (! empty($googleAvailable))
        <a class="pof-btn pof-btn-secondary pof-google" href="{{ route('register.google') }}" data-role="google-signup" rel="nofollow">
            @include('auth.partials._google-mark')
            <span>{{ __('Continue with Google') }}</span>
        </a>
        <div class="pof-divider" aria-hidden="true">{{ __('or with email') }}</div>
    @endif

    <form method="POST" action="{{ route('register.account.store') }}" class="pof-form pof-actions" style="gap:16px" novalidate data-role="offer-signup-account-form">
        @csrf
        <div class="pof-two">
            <div class="pof-field">
                <label for="first_name">{{ __('First name') }}</label>
                <input id="first_name" name="first_name" type="text" class="pof-input @error('first_name') is-invalid @enderror"
                       value="{{ old('first_name', $account['first_name'] ?? '') }}" required autocomplete="given-name" autofocus>
                @error('first_name') <p class="pof-field-error">{{ $message }}</p> @enderror
            </div>
            <div class="pof-field">
                <label for="last_name">{{ __('Last name') }}</label>
                <input id="last_name" name="last_name" type="text" class="pof-input @error('last_name') is-invalid @enderror"
                       value="{{ old('last_name', $account['last_name'] ?? '') }}" autocomplete="family-name">
                @error('last_name') <p class="pof-field-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="pof-field">
            <label for="email">{{ __('Email') }}</label>
            <input id="email" name="email" type="email" class="pof-input @error('email') is-invalid @enderror"
                   value="{{ old('email', $account['email'] ?? '') }}" required autocomplete="email">
            @error('email') <p class="pof-field-error">{{ $message }}</p> @enderror
        </div>

        <div class="pof-field">
            <label for="password">{{ __('Password') }}</label>
            <div class="pof-input-wrap">
                <input id="password" name="password" type="password" class="pof-input @error('password') is-invalid @enderror"
                       placeholder="{{ __('At least 8 characters') }}" required minlength="8" autocomplete="new-password">
                <button type="button" class="pof-eye" data-role="password-toggle" aria-controls="password" aria-pressed="false"
                        aria-label="{{ __('Show password') }}" data-label-show="{{ __('Show password') }}" data-label-hide="{{ __('Hide password') }}">
                    <svg class="pof-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                </button>
            </div>
            @error('password') <p class="pof-field-error">{{ $message }}</p> @enderror
        </div>

        <button type="submit" class="pof-btn pof-btn-primary" data-role="offer-signup-continue">
            {{ __('Create account') }}
            <svg class="pof-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </button>
    </form>

    <p class="pof-fine" style="text-align:start">
        {{ __('Already have an account?') }}
        <a href="{{ route('login') }}" data-role="offer-signup-login"><b>{{ __('Log in') }}</b></a>
    </p>

    @include('offers.signup._legal')
@endsection

@push('scripts')
    <script>
        document.querySelectorAll('[data-role="password-toggle"]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('aria-controls'));
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                btn.setAttribute('aria-label', btn.getAttribute(show ? 'data-label-hide' : 'data-label-show'));
            });
        });
    </script>
@endpush
