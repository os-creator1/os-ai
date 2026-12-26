<div class="card border-primary" data-role="guided-setup-resume">
    <div class="card-body p-1 d-flex flex-wrap align-items-center gap-1">
        <div class="flex-grow-1" style="min-width: 14rem">
            <h5 class="mb-50">{{ $gs['built'] ? 'Finish your setup checklist' : 'Finish setting up your business' }}</h5>
            <div class="progress" style="height: .4rem; max-width: 20rem" role="progressbar" aria-label="Setup progress" aria-valuenow="{{ $gs['percent'] }}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width: {{ $gs['percent'] }}%"></div></div>
        </div>
        <a class="btn btn-primary btn-sm" href="{{ route('customer.guided-setup.show', ['session' => $gs['session']->uid]) }}">Resume setup</a>
        <form method="POST" action="{{ route('customer.guided-setup.dismiss', ['session' => $gs['session']->uid]) }}">@csrf<button class="btn btn-link btn-sm text-muted">Not now</button></form>
    </div>
</div>
