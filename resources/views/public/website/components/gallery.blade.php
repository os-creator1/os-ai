{{-- Website Component Library — gallery (contract §7.2). Plain escaped text only. --}}
<section class="website-section website-gallery">
    @if (! empty($data['heading']))
        <h2 class="wd-section-title">{{ ($design ?? null) ? $design->sectionHeading((string) $data['heading']) : $data['heading'] }}</h2>
    @endif
    <div class="website-gallery-grid">
        @foreach (($data['items'] ?? []) as $item)
            @if (! empty($item['image']) && isset($assetsByUid[$item['image']]))
                <div class="website-gallery-item">
                    {{-- An owner-supplied https address (a press or award mention) makes the picture a link; nothing else is ever linked. --}}
                    @if (! empty($item['link_url']) && \App\Library\Website\Design\WebsiteLegalLinks::clean($item['link_url']) !== null)
                        <a href="{{ $item['link_url'] }}" rel="noopener noreferrer" target="_blank">{{ \App\Library\Website\Media\ResponsiveImage::tag($assetsByUid[$item['image']], '(min-width: 960px) 33vw, 50vw') }}</a>
                    @else
                        {{ \App\Library\Website\Media\ResponsiveImage::tag($assetsByUid[$item['image']], '(min-width: 960px) 33vw, 50vw') }}
                    @endif
                </div>
            @endif
        @endforeach
    </div>
</section>
