@extends('layouts/contentLayoutMaster')

@section('title', 'Guided setup')

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-body p-2 p-md-3">
                    <h2 class="h3">Let's set up your business. What's your website?</h2>
                    <p class="text-muted">We'll read what you already have, ask only what's missing, and prepare your account. Nothing is sent or published without your say-so. No website? That's fine too.</p>

                    @foreach($waiting as $draft)
                        @php $mine = $businesses->first(fn ($b) => (int) $b->workspace_id === (int) $draft->shared_with_workspace_id); @endphp
                        @if($mine)
                            <form method="POST" action="{{ route('customer.guided-setup.claim', ['session' => $draft->uid]) }}" class="border rounded p-1 mb-1 d-flex flex-wrap gap-1 align-items-center justify-content-between">
                                @csrf
                                <span>Your agency prepared a setup for <strong>{{ $draft->label }}</strong>.</span>
                                <button class="btn btn-primary btn-sm">Review it for {{ $mine->name }}</button>
                            </form>
                        @endif
                    @endforeach

                    @forelse($businesses as $b)
                        <form method="POST" action="{{ route('customer.guided-setup.start') }}" class="d-inline-block me-1 mb-1">
                            @csrf
                            <input type="hidden" name="business" value="{{ $b->uid }}">
                            <button class="btn btn-primary">{{ $businesses->count() === 1 ? 'Start' : 'Set up '.$b->name }}</button>
                        </form>
                    @empty
                        <form method="POST" action="{{ route('customer.guided-setup.start') }}">
                            @csrf
                            <button class="btn btn-primary">Start</button>
                        </form>
                    @endforelse

                    @if($missing)
                        <div class="border-top mt-1 pt-1" data-role="setup-missing">
                            <h5>Still missing from your account</h5>
                            <ul class="mb-0">@foreach($missing as $item)<li>{{ $item }}</li>@endforeach</ul>
                            <p class="small text-muted mt-50 mb-0">Setup only fills gaps. Anything you already have stays as it is.</p>
                        </div>
                    @endif

                    <p class="mt-1 mb-0">
                        @if($classic)
                            <a href="{{ route('customer.onboarding.show', ['classic' => 1]) }}">Use classic setup instead</a>
                        @else
                            <a href="{{ route('user.home') }}">Skip for now</a>
                        @endif
                    </p>

                    @include('customer.guided-setup._agency-links')
                </div>
            </div>
        </div>
    </div>
@endsection
