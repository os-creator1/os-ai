{{-- The existing failure/retry flow: the owner is sent back to the setup review, where Generate can be pressed again. --}}
<div class="fb-failed" data-state="failed" role="alert">
    <h1 tabindex="-1" data-testid="generation-failed-title">We couldn't finish building your website</h1>
    <p data-message>{{ $outcomeMessage }}</p>
    <a class="btn btn-primary" href="{{ $failUrl }}">Go back and try again</a>
</div>
