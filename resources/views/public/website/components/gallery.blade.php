{{-- Website Component Library — gallery (contract §7.2). Plain escaped text only. --}}
<section class="website-section website-gallery">
    @if (! empty($data['heading']))
        <h2 class="wd-section-title">{{ ($design ?? null) ? $design->sectionHeading((string) $data['heading']) : $data['heading'] }}</h2>
    @endif
    @php
        // A gallery whose photos carry tile shapes is laid out as a masonry of four columns: each photo goes to the currently
        // shortest column (tile heights are proportional to 16:9, 3:2 and 1:1), so the owner's order is the reading order of the wall. On a phone the columns read one after another (the reference does the same).
        $items = array_values(array_filter(($data['items'] ?? []), fn ($i) => ! empty($i['image']) && isset($assetsByUid[$i['image']])));
        $masonry = collect($items)->contains(fn ($i) => ! empty($i['shape']));
        $columns = [[], [], [], []];
        if ($masonry) {
            $sums = [0, 0, 0, 0];
            foreach ($items as $i) {
                $h = ($i['shape'] ?? '') === 'square' ? 288 : (($i['shape'] ?? '') === 'wide' ? 162 : 192);
                $c = array_search(min($sums), $sums, true);
                $columns[$c][] = $i;
                $sums[$c] += $h;
            }
        } else {
            $columns = [$items];
        }
    @endphp
    <div class="website-gallery-grid @if ($masonry) website-gallery-masonry @endif">
        @foreach ($columns as $column)
        @if ($masonry)<div class="website-gallery-column">@endif
        @foreach ($column as $item)
            @if (true)
                <div class="website-gallery-item @if (! empty($item['shape'])) website-gallery-item-{{ $item['shape'] === 'square' ? 'square' : 'wide' }} @endif">
                    {{-- An owner-supplied https address (a press or award mention) makes the picture a link; nothing else is ever linked. --}}
                    @if (! empty($item['link_url']) && \App\Library\Website\Design\WebsiteLegalLinks::clean($item['link_url']) !== null)
                        <a href="{{ $item['link_url'] }}" rel="noopener noreferrer" target="_blank">{{ \App\Library\Website\Media\ResponsiveImage::tag($assetsByUid[$item['image']], '(min-width: 960px) 33vw, 50vw', ['rendition_sizes' => '(max-width: 767px) 768px, (max-width: 1199px) 900px, 1200px']) }}</a>
                    @else
                        {{ \App\Library\Website\Media\ResponsiveImage::tag($assetsByUid[$item['image']], '(min-width: 960px) 33vw, 50vw', ['rendition_sizes' => '(max-width: 767px) 768px, (max-width: 1199px) 900px, 1200px']) }}
                    @endif
                </div>
            @endif
        @endforeach
        @if ($masonry)</div>@endif
        @endforeach
    </div>
</section>
