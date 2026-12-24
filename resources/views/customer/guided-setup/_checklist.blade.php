@php $action = fn (string $name) => route('customer.guided-setup.'.$name, ['session' => $setup->uid]); @endphp
<div class="card" id="gs-checklist">
    <div class="card-body">
        <h3 class="h4">{{ $setup->activated_at ? 'Your setup is finished' : 'Your checklist' }}</h3>

        @if($checklist['prepared'])
            <h5 class="mt-1">Prepared</h5>
            <ul class="list-unstyled mb-1">
                @foreach($checklist['prepared'] as $item)
                    <li class="border-top py-50">
                        <strong>{{ $item['title'] }}</strong> <span class="text-muted small">{{ $item['detail'] }}</span>
                        @if($item['url'])<a class="small ms-50" href="{{ $item['url'] }}">Edit</a>@endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if($checklist['missing'])
            <h5 class="mt-1">Still missing</h5>
            <ul class="list-unstyled mb-1">
                @foreach($checklist['missing'] as $item)
                    <li class="border-top py-50"><strong>{{ $item['title'] }}</strong> <span class="text-muted small">{{ $item['detail'] }}</span>
                        @if($item['url'])<a class="small ms-50" href="{{ $item['url'] }}">Open</a>@endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if($checklist['approvals'])
            <h5 class="mt-1">Ready — switch on what you want</h5>
            <form method="POST" action="{{ $action('approve') }}" data-setup-form class="mb-1">
                @csrf
                @foreach($checklist['approvals'] as $item)
                    <label class="d-flex gap-50 border-top py-50">
                        <input type="checkbox" class="form-check-input" name="items[]" value="{{ $item['key'] }}" @checked($item['done']) @disabled($item['done'])>
                        <span><strong>{{ $item['title'] }}</strong>
                            @if($item['done'])<span class="badge bg-light-success">On</span>@endif
                            @if($item['public'])<span class="badge bg-light-info">Public</span>@endif
                            @if($item['sends'])<span class="badge bg-light-warning">Can send messages</span>@endif
                            <span class="d-block small text-muted">{{ $item['detail'] }}</span></span>
                    </label>
                @endforeach
                @if(collect($checklist['approvals'])->contains('done', false))
                    <button class="btn btn-primary btn-sm">Switch on the ticked items</button>
                @endif
            </form>
        @endif

        @if($checklist['review'])
            <h5 class="mt-1">Review before it goes live</h5>
            <ul class="list-unstyled mb-1">
                @foreach($checklist['review'] as $item)
                    <li class="border-top py-50">
                        <strong>{{ $item['title'] }}</strong>
                        @if($item['sends'] ?? false)<span class="badge bg-light-warning">Can send messages</span>@endif
                        @if($item['public'] ?? false)<span class="badge bg-light-info">Public</span>@endif
                        <span class="d-block small text-muted">{{ $item['detail'] }}</span>
                        @if($item['url'])<a class="small" href="{{ $item['url'] }}">Open</a>@endif
                    </li>
                @endforeach
            </ul>
        @endif

        <h5 class="mt-1">Connections — each needs your sign-in</h5>
        <ul class="list-unstyled mb-1">
            @foreach($checklist['connections'] as $item)
                <li class="border-top py-50 d-flex flex-wrap justify-content-between gap-50">
                    <span><strong>{{ $item['title'] }}</strong>
                        @if($item['cost'])<span class="badge bg-light-warning">Costs money</span>@endif
                        <span class="d-block small text-muted">{{ $item['about'] }} {{ $item['cost'] }}</span>
                        @if(in_array($item['key'], ['analytics', 'search_console'], true))<span class="d-block small text-muted">{{ $item['message'] }}</span>@endif
                    </span>
                    <span>
                        @if($item['status'] === 'connected')
                            <span class="badge bg-light-success">Connected</span>
                        @elseif($item['url'])
                            <a class="btn btn-sm btn-outline-primary" href="{{ $item['url'] }}" target="_blank" rel="noopener">{{ in_array($item['key'], ['analytics', 'search_console'], true) ? 'Open tracking' : 'Connect' }}</a>
                        @else
                            <span class="badge bg-light-secondary">Not in your plan</span>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>

        @unless($setup->activated_at)
            <form method="POST" action="{{ $action('finish') }}" data-setup-form>@csrf<button class="btn btn-success">Finish setup</button></form>
            <p class="small text-muted mt-50 mb-0">Finishing doesn't switch anything else on.</p>
        @endunless
    </div>
</div>
