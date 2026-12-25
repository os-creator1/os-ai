<div class="card mb-1" data-role="setup-overview">
    <div class="card-body p-1">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-1">
            <h3 class="h5 mb-0">At a glance</h3>
            @if($overview['next']['action'])
                <form method="POST" action="{{ $action($overview['next']['action']) }}" data-setup-form class="gs-next">
                    @csrf<button class="btn btn-primary w-100" data-role="next-action">{{ $overview['next']['label'] }}</button>
                </form>
            @elseif($overview['next']['anchor'])
                <a class="btn btn-primary gs-next" data-role="next-action" href="#{{ $overview['next']['anchor'] }}">{{ \Illuminate\Support\Str::limit($overview['next']['label'], 70) }}</a>
            @else
                <span class="fw-bolder" data-role="next-action">{{ $overview['next']['label'] }}</span>
            @endif
        </div>
        <dl class="row mb-0 mt-50 small gs-card">
            @foreach(array_filter([
                'Found' => implode(' · ', $overview['found']),
                'To confirm' => implode(' · ', array_filter([
                    $overview['confirm'] ? $overview['confirm'].' that look right' : null,
                    $overview['check'] ? $overview['check'].' to check one by one' : null,
                ])),
                'Still missing' => implode(' · ', $overview['missing']),
                'Done' => implode(' · ', $overview['done']),
            ]) as $term => $value)
                <dt class="col-sm-3">{{ $term }}</dt><dd class="col-sm-9 mb-25" data-overview="{{ \Illuminate\Support\Str::slug($term) }}">{{ $value }}</dd>
            @endforeach
        </dl>
        @if($overview['create'])
            <details class="small" data-keep="will-create">
                <summary>Will be created ({{ count($overview['create']) }})</summary>
                <div>{{ implode(' · ', $overview['create']) }}. Anything you already have is kept.</div>
                @if($overview['excluded'])<div class="text-muted">Not in your plan: {{ implode(' · ', $overview['excluded']) }}</div>@endif
            </details>
        @endif
        @if($overview['optional'])
            <div class="small text-muted"><a href="#gs-connections">Optional connections</a>: {{ implode(' · ', $overview['optional']) }}. You can do these any time.</div>
        @endif
    </div>
</div>
