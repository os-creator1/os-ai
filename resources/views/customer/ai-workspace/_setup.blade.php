{{-- The existing setup journey's own steps (HomeSetupJourney). Session 4's onboarding panel replaces this through OnboardingPanelProvider. --}}
<section class="aiw-section" aria-labelledby="aiw-setup-title" data-role="ai-home-setup">
    <h2 class="aiw-h2" id="aiw-setup-title">Finish setting up <span class="aiw-muted">{{ $setup['done'] }} of {{ count($setup['steps']) }} done</span></h2>
    @if(config('guided_setup.enabled') && \Illuminate\Support\Facades\Route::has('customer.guided-setup.index'))
        <p><a class="btn btn-sm btn-primary" href="{{ route('customer.guided-setup.index') }}">Set this up with Grove</a></p>
    @endif
    <ul class="aiw-list">
        @foreach($setup['steps'] as $step)
            <li class="aiw-row">
                <div class="aiw-row__main">
                    <span class="aiw-row__title">{{ $step['title'] }}</span>
                    <span class="aiw-row__detail">{{ $step['outcome'] }}</span>
                </div>
                @if($step['done'])
                    <span class="aiw-pill" data-status="completed">Done</span>
                @elseif($step['action'] !== null)
                    <a class="btn btn-sm btn-outline-secondary" href="{{ $step['action']['url'] }}">{{ $step['action']['label'] }}</a>
                @endif
            </li>
        @endforeach
    </ul>
</section>
