{{-- Website Component Library — text (contract §7.2). Plain escaped text only; an owner-written document or content band arrives as structured blocks (heading / paragraph / list) whose links are validated by PageContent::inline(). --}}
@php
    $blocks = (array) ($data['blocks'] ?? []);
    // The structured blocks are shown only while they still say what the body says; once the owner edits the body in the page editor, the edited body wins.
    if ($blocks !== [] && trim((string) ($data['body'] ?? '')) !== \App\Library\Website\Setup\PageContent::plain($blocks)) {
        $blocks = [];
    }
    $iconAsset = ! empty($data['icon']) ? ($assetsByUid[$data['icon']] ?? null) : null;
@endphp
<section class="website-section website-text @if ($blocks !== []) website-richtext @endif">
    @if ($iconAsset)
        <div class="wd-cta-icon">{{ \App\Library\Website\Media\ResponsiveImage::tag($iconAsset, '120px', ['alt' => '']) }}</div>
    @endif
    @if (! empty($data['heading']))
        <h2 class="wd-section-title">{{ ($design ?? null) ? $design->sectionHeading((string) $data['heading']) : $data['heading'] }}</h2>
    @endif
    <div class="website-text-body">
        @if ($blocks !== [])
            @foreach ($blocks as $block)
                @if (($block['type'] ?? '') === 'heading')
                    @php($level = max(2, min(4, (int) ($block['level'] ?? 3))))
                    <h{{ $level }} class="website-richtext-heading">{!! \App\Library\Website\Setup\PageContent::inline((string) ($block['text'] ?? ''), $pageUrls ?? []) !!}</h{{ $level }}>
                @elseif (($block['type'] ?? '') === 'list')
                    <ul class="website-richtext-list">
                        @foreach ((array) ($block['items'] ?? []) as $item)
                            <li>
                                @if (! empty($item['name']))
                                    <span class="website-richtext-name">@if (! empty($item['url']))<a href="{{ $item['url'] }}" rel="noopener noreferrer" @if (str_starts_with(strtolower((string) $item['url']), 'http')) target="_blank" @endif>{{ $item['name'] }}</a>@else{{ $item['name'] }}@endif</span>
                                    @if (! empty($item['description']))<p>{!! \App\Library\Website\Setup\PageContent::inline((string) $item['description'], $pageUrls ?? []) !!}</p>@endif
                                @else
                                    {!! \App\Library\Website\Setup\PageContent::inline((string) ($item['text'] ?? ''), $pageUrls ?? []) !!}
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @elseif (trim((string) ($block['text'] ?? '')) !== '')
                    <p>{!! \App\Library\Website\Setup\PageContent::inline((string) $block['text'], $pageUrls ?? []) !!}</p>
                @endif
            @endforeach
        @else
            @foreach (explode("\n", $data['body'] ?? '') as $paragraph)
                @if (trim($paragraph) !== '')
                    <p>{{ $paragraph }}</p>
                @endif
            @endforeach
        @endif
    </div>
</section>
