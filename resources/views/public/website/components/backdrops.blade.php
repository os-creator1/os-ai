{{--
    Website Component Library — backdrops (Website Builder redesign). Built
    server-side from the Business's own backdrop rows (never AI). Each
    backdrop shows its first photo as a card; extra photos appear as small
    thumbnails. Plain escaped text only.
--}}
<section class="website-section website-backdrops @if ($design ?? null) wd-backdrops @endif" data-testid="backdrops-section">
    @if (! empty($data['heading']))
        <h2 class="wd-section-title">{{ ($design ?? null) ? $design->sectionHeading((string) $data['heading']) : $data['heading'] }}</h2>
    @endif
    @if (! empty($data['intro']))
        <p class="wd-section-intro wd-features-intro @if (in_array($data['intro_size'] ?? null, ['small', 'medium', 'large'], true)) wd-features-intro-{{ $data['intro_size'] }} @endif">{{ $data['intro'] }}</p>
    @endif
    <div class="website-backdrops-grid @if ($design ?? null) wd-grid @endif">
        @foreach (($data['items'] ?? []) as $item)
            @php($images = $item['images'] ?? [])
            <figure class="website-backdrop-card @if ($design ?? null) wd-card @endif">
                @php($ownImage = ! empty($item['image']) && isset($assetsByUid[$item['image']]) ? $assetsByUid[$item['image']] : null)
                @php($phoneImage = ! empty($item['mobile_image']) && isset($assetsByUid[$item['mobile_image']]) ? $assetsByUid[$item['mobile_image']] : null)
                @if ($ownImage !== null || $phoneImage !== null)
                    {{-- The owner chose this row's photo (and optionally another for phones, up to 767px wide); the phone photo is only shown there. --}}
                    @if ($ownImage === null && ! empty($images[0]['url']))
                        {{-- Only a phone photo was chosen: the row keeps its own photo everywhere else. --}}
                        {{ \App\Library\Website\Media\ResponsiveImage::tag($images[0], '(min-width: 960px) 360px, 100vw', ['alt' => $images[0]['alt_text'] ?? ($item['name'] ?? ''), 'class' => 'wd-row-photo wd-row-photo-desktop']) }}
                    @endif
                    @if ($ownImage !== null)
                        {{ \App\Library\Website\Media\ResponsiveImage::tag($ownImage, '(min-width: 960px) 360px, 100vw', ['alt' => $ownImage['alt_text'] ?? ($item['name'] ?? ''), 'class' => $phoneImage !== null ? 'wd-row-photo wd-row-photo-desktop' : 'wd-row-photo']) }}
                    @endif
                    @if ($phoneImage !== null)
                        {{ \App\Library\Website\Media\ResponsiveImage::tag($phoneImage, '100vw', ['alt' => $phoneImage['alt_text'] ?? ($item['name'] ?? ''), 'class' => 'wd-row-photo wd-row-photo-phone']) }}
                    @endif
                @elseif (! empty($images[0]['url']))
                    {{-- A square or tall picture (a cut-out sheet, for example) is shown at a fixed small size instead of stretching to the row's photo width. --}}
                    @php($squareish = ! empty($images[0]['width']) && ! empty($images[0]['height']) && ($images[0]['width'] / max(1, $images[0]['height'])) < 1.2)
                    {{ \App\Library\Website\Media\ResponsiveImage::tag($images[0], '(min-width: 960px) 360px, 100vw', ['alt' => $images[0]['alt_text'] ?? ($item['name'] ?? ''), 'class' => $squareish ? 'wd-feature-image-square' : '']) }}
                @endif
                <figcaption>
                    <h3>{{ $item['name'] ?? '' }}</h3>
                    @if (! empty($item['description']))
                        <p>{{ $item['description'] }}</p>
                    @endif
                    {{-- An optional owner-chosen link on a feature row: the site's own Gallery / Backdrops page, or the live booking action. --}}
                    @php($linkTo = $item['link_to'] ?? null)
                    @php($linkUrl = $linkTo === 'gallery' ? (($pageUrls ?? [])['gallery'] ?? null) : ($linkTo === 'backdrops' ? (($pageUrls ?? [])['backdrops'] ?? null) : ($linkTo === 'availability' ? (($siteCta ?? null)['url'] ?? null) : null)))
                    @if (! empty($item['link_label']) && $linkUrl)
                        <a class="wd-feature-link @if (($item['link_style'] ?? 'link') === 'button') wd-btn wd-btn-primary @endif" href="{{ $linkUrl }}">{{ $item['link_label'] }}</a>
                    @endif
                </figcaption>
            </figure>
        @endforeach
    </div>
</section>
