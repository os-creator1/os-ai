@php
    $action = fn (string $name, array $extra = []) => route('customer.guided-setup.'.$name, ['session' => $setup->uid] + $extra);
    $state = $setup->connections ?? [];
    $done = $connections->where('status', 'connected')->count();
@endphp
<div class="card" id="gs-connections">
    <div class="card-body">
        <h4 class="card-title">Connections <span class="badge bg-light-secondary">{{ $done }} of {{ $connections->where('status', '!=', 'unavailable')->count() }}</span></h4>
        <p class="small text-muted">You sign in on each service's own secure screen and are brought back here. We never ask for a password in the chat.</p>
        <ul class="list-unstyled mb-0">
            @foreach($connections as $key => $item)
                @php $last = $state[$key] ?? []; $properties = $last['properties'] ?? []; @endphp
                <li class="border-top py-50 gs-card" data-connection="{{ $key }}" data-status="{{ $item['status'] }}">
                    <div class="d-flex flex-wrap justify-content-between gap-50">
                        <span class="flex-grow-1" style="min-width: 12rem"><strong>{{ $item['title'] }}</strong>
                            @if($item['cost'])<span class="badge bg-light-warning">Costs money</span>@endif
                            <span class="d-block small text-muted">{{ $item['about'] }} {{ $item['cost'] }}</span>
                            @if($item['status'] !== 'connected')<span class="d-block small text-muted">{{ $item['message'] }}</span>@endif
                            @if($item['status'] !== 'connected' && ($last['status'] ?? null) === 'failed')<span class="d-block small text-danger">Last try failed: {{ $last['error'] }}</span>@endif
                            @if($item['status'] !== 'connected' && ($last['status'] ?? null) === 'not_finished')<span class="d-block small text-warning">Last try wasn't finished.</span>@endif
                        </span>
                        <span class="d-flex gap-50 align-items-start">
                            @if($item['status'] === 'connected')
                                <span class="badge bg-light-success">Connected</span>
                            @elseif($item['status'] === 'unavailable')
                                <span class="badge bg-light-secondary">Not available</span>
                            @elseif($item['self_serve'] && $item['status'] === 'partial')
                                <span class="badge bg-light-warning">One step left</span>
                            @else
                                <form method="POST" action="{{ $action('connections.start', ['connection' => $key]) }}">@csrf
                                    <button class="btn btn-sm btn-outline-primary">{{ $item['status'] === 'partial' ? 'Continue' : (isset($last['attempts']) ? 'Try again' : 'Connect') }}</button>
                                </form>
                                @if(($last['status'] ?? null) === 'skipped')
                                    <span class="badge bg-light-secondary">Skipped</span>
                                @else
                                    <form method="POST" action="{{ $action('connections.skip', ['connection' => $key]) }}" data-setup-form>@csrf<button class="btn btn-sm btn-link text-muted">Skip</button></form>
                                @endif
                            @endif
                        </span>
                    </div>
                    @if($item['self_serve'] && $item['status'] === 'partial')
                        <form method="POST" action="{{ $action('connections.property', ['connection' => $key]) }}" class="d-flex flex-wrap gap-50 mt-50">
                            @csrf
                            @if($properties)
                                <label class="visually-hidden" for="gs-property-{{ $key }}">Which {{ $item['title'] }} to use</label>
                                <select class="form-select form-select-sm w-auto flex-grow-1" id="gs-property-{{ $key }}" name="property" required>
                                    @foreach($properties as $property)<option value="{{ $property['id'] }}">{{ $property['label'] }}</option>@endforeach
                                </select>
                                <button class="btn btn-sm btn-primary">Use this one</button>
                            @else
                                <button class="btn btn-sm btn-primary">Show what I can choose</button>
                                @if($last['error'] ?? null)<span class="small text-danger">{{ $last['error'] }}</span>@endif
                            @endif
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
</div>
