{{-- Guided setup's own checklist. Every change happens on its screens; this only shows and links. --}}
<section class="aiw-panel" aria-labelledby="aiw-setup-title" data-role="ai-home-guided-setup">
    <div class="aiw-panel__head">
        <h2 class="aiw-h2" id="aiw-setup-title">Finish setting up</h2>
        @if($guided['done'] !== [] || $guided['missing'] !== [])<small>{{ count($guided['done']) }} of {{ count($guided['done']) + count($guided['missing']) }} prepared</small>@endif
        <a class="aiw-btn aiw-btn--s aiw-btn--primary" href="{{ $guided['url'] }}">Continue setup</a>
    </div>

    @if($guided['missing'] !== [] || $guided['toSwitchOn'] !== [] || $guided['toReview'] !== [])
        <ul class="aiw-list">
            @foreach([['Missing', $guided['missing']], ['Waiting for you', $guided['toSwitchOn']], ['To review', $guided['toReview']]] as [$label, $items])
                @foreach($items as $item)
                    <li class="aiw-row">
                        <div class="aiw-row__main">
                            <span class="aiw-muted">{{ $label }}</span>
                            <span class="aiw-row__title">{{ $item['title'] }}</span>
                            @if($item['detail'] !== '')<span class="aiw-row__detail">{{ $item['detail'] }}</span>@endif
                        </div>
                        @if($item['url'])<a class="aiw-btn aiw-btn--s" href="{{ $item['url'] }}">Open</a>@endif
                    </li>
                @endforeach
            @endforeach
        </ul>
    @endif

    @if($guided['done'] !== [])
        <details class="aiw-panel__body">
            <summary>What has been set up ({{ count($guided['done']) }})</summary>
            <ul class="aiw-list">
                @foreach($guided['done'] as $item)
                    <li class="aiw-row">
                        <div class="aiw-row__main"><span class="aiw-row__title">{{ $item['title'] }}</span>@if($item['detail'] !== '')<span class="aiw-row__detail">{{ $item['detail'] }}</span>@endif</div>
                        <span class="aiw-pill" data-status="completed">Done</span>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if($guided['connections'] !== [])
        <div class="aiw-panel__head"><h3 class="aiw-h2">Connections</h3></div>
        <ul class="aiw-list">
            @foreach($guided['connections'] as $connection)
                <li class="aiw-row" data-role="aiw-connection" data-key="{{ $connection['key'] }}">
                    <div class="aiw-row__main">
                        <span class="aiw-row__title">{{ $connection['title'] }}</span>
                        <span class="aiw-row__detail">{{ in_array($connection['key'], ['analytics', 'search_console'], true) || $connection['status'] === 'connected' ? $connection['message'] : $connection['about'] }}@if($connection['status'] !== 'connected' && $connection['cost']) · {{ $connection['cost'] }}@endif</span>
                    </div>
                    @if($connection['status'] === 'connected')
                        <span class="aiw-pill" data-status="completed">Connected</span>
                    @elseif($connection['url'])
                        <a class="aiw-btn aiw-btn--s" href="{{ $connection['url'] }}">{{ in_array($connection['key'], ['analytics', 'search_console'], true) ? 'Open' : 'Connect' }}</a>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
