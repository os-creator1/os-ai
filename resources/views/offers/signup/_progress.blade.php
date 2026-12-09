<div class="pof-steps" data-role="signup-progress">
    <p class="pof-steps-label">{{ __('Step :current of :total', ['current' => $step, 'total' => 2]) }} &middot; {{ $label }}</p>
    <div class="pof-bar" role="progressbar" aria-label="{{ __('Signup progress') }}" aria-valuenow="{{ $step }}" aria-valuemin="1" aria-valuemax="2">
        <span class="on"></span><span @class(['on' => $step >= 2])></span>
    </div>
</div>
