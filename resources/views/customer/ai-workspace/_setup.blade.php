{{-- The existing setup journey's own steps (HomeSetupJourney). Session 4's onboarding panel replaces this through OnboardingPanelProvider. --}}
<section class="aiw-panel" aria-labelledby="aiw-setup-title" data-role="ai-home-setup">
    <div class="aiw-panel__head"><h2 class="aiw-h2" id="aiw-setup-title">Finish setting up</h2><small>{{ $setup['done'] }} of {{ count($setup['steps']) }} done</small></div>
    @if(config('guided_setup.enabled') && \Illuminate\Support\Facades\Route::has('customer.guided-setup.index'))
        <p class="aiw-panel__body m-0"><a class="aiw-btn aiw-btn--s aiw-btn--primary" href="{{ route('customer.guided-setup.index') }}">Set this up with Grove</a></p>
    @endif
    @php $next = collect($setup['steps'])->first(fn ($s) => ! $s['done']); @endphp
    @if($next)
        <div class="aiw-row">
            <span class="aiw-row__main"><span class="aiw-row__title">{{ $next['title'] }}</span><span class="aiw-row__detail">{{ $next['outcome'] }}</span></span>
            @if($next['action'] !== null)<a class="aiw-btn aiw-btn--s" href="{{ $next['action']['url'] }}">{{ $next['action']['label'] }}</a>@endif
        </div>
    @endif
    <details class="aiw-panel__body">
        <summary>All steps</summary>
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
                        <a class="aiw-btn aiw-btn--s" href="{{ $step['action']['url'] }}">{{ $step['action']['label'] }}</a>
                    @endif
                </li>
            @endforeach
        </ul>
    </details>
</section>
