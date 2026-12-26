{{-- The design's sidebar, on AI Home. Every link is one the Classic menu already offers this person. --}}
<aside class="aiw-side" id="aiw-side" aria-label="Workspace">
    <div class="aiw-actions">
        <a class="aiw-side__logo" href="{{ route('user.home') }}"><x-branding-logo variant="full" background="light" adaptive /></a>
        <span class="aiw-sp"></span>
        <button type="button" class="aiw-btn aiw-btn--quiet aiw-btn--icon aiw-side__close" data-aiw-menu aria-label="Close menu">@include('customer.ai-workspace._i', ['n' => 'x'])</button>
    </div>
    <button type="button" class="aiw-biz" data-aiw-switch aria-label="Switch business or account">
        <span class="aiw-av">{{ $business['initials'] }}</span>
        <span><b>{{ $business['name'] }}</b>@if($business['place'])<small>{{ $business['place'] }}</small>@endif</span>
        @include('customer.ai-workspace._i', ['n' => 'down'])
    </button>
    @if($conversations !== null)<button type="button" class="aiw-new" data-aiw-new>@include('customer.ai-workspace._i', ['n' => 'plus'])<span>New chat</span></button>@endif
    <nav class="aiw-nav" aria-label="Modules" data-role="ai-home-modules">
        <a href="{{ route('user.home') }}" aria-current="page" data-aiw-home>@include('customer.ai-workspace._i', ['n' => 'home'])<span>Home</span></a>
        @foreach($nav['primary'] as $item)
            <a href="{{ $item['url'] }}">@include('customer.ai-workspace._i', ['n' => $item['icon']])<span>{{ $item['label'] }}</span></a>
        @endforeach
        @if($nav['more'] !== [])
            <details>
                <summary>@include('customer.ai-workspace._i', ['n' => 'more'])<span>More</span></summary>
                @foreach($nav['more'] as $item)<a href="{{ $item['url'] }}">{{ $item['label'] }}</a>@endforeach
            </details>
        @endif
    </nav>
    @if($conversations !== null)
    <div class="aiw-recent" data-role="ai-home-conversations">
        <h2>Recent</h2>
        @forelse($conversations as $conversation)
            <button type="button" data-open-conversation="{{ $conversation['uid'] }}" title="{{ $conversation['title'] }}">{{ $conversation['title'] }}</button>
        @empty
            <button type="button" data-aiw-new>Your conversations appear here</button>
        @endforelse
    </div>
    @endif
    <span class="aiw-sp"></span>
    <nav class="aiw-nav" aria-label="Account">
        <form method="POST" action="{{ route('user.account.workspace-mode') }}" class="m-0">
            @csrf
            <input type="hidden" name="mode" value="classic">
            <button type="submit">@include('customer.ai-workspace._i', ['n' => 'classic'])<span>Classic MotionGrove</span></button>
        </form>
        @if($nav['settings'])<a href="{{ $nav['settings'] }}">@include('customer.ai-workspace._i', ['n' => 'gear'])<span>Settings</span></a>@endif
    </nav>
</aside>
<button type="button" class="aiw-scrim" data-aiw-menu aria-label="Close menu" hidden></button>

<div class="aiw-mtop">
    <button type="button" class="aiw-btn aiw-btn--quiet aiw-btn--icon" data-aiw-menu aria-controls="aiw-side" aria-expanded="false" aria-label="Menu">@include('customer.ai-workspace._i', ['n' => 'side'])</button>
    <button type="button" class="aiw-biz" data-aiw-switch aria-label="Switch business or account">
        <span class="aiw-av">{{ $business['initials'] }}</span><span><b>{{ $business['name'] }}</b></span>@include('customer.ai-workspace._i', ['n' => 'down'])
    </button>
    <button type="button" class="aiw-btn aiw-btn--quiet aiw-btn--icon" data-aiw-palette aria-label="Search and commands">@include('customer.ai-workspace._i', ['n' => 'search'])</button>
</div>
<nav class="aiw-mtab" aria-label="Main">
    <a href="{{ route('user.home') }}" aria-current="page" data-aiw-home>@include('customer.ai-workspace._i', ['n' => 'home'])Home</a>
    @foreach(array_slice(array_values(array_filter($nav['primary'], fn ($i) => in_array($i['key'], ['conversations', 'calendar', 'opportunities'], true))), 0, 3) as $item)
        <a href="{{ $item['url'] }}">@include('customer.ai-workspace._i', ['n' => $item['icon']]){{ $item['label'] }}</a>
    @endforeach
    <button type="button" data-aiw-menu>@include('customer.ai-workspace._i', ['n' => 'more'])More</button>
</nav>
