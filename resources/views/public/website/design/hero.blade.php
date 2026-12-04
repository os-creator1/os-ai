{{--
    Website V1 final — the template-owned hero. Four layouts (fullbleed /
    centered / split / split-soft). It is never a placeholder: the image is the
    section's own, else the owner's hero image, else the first real photo
    already on the page; with no photo at all the design shows its own
    polished typographic hero (a composed gradient field, no empty frame).
    The primary button is the section's own CTA when it truly points
    somewhere, else the site's resolved CTA — never a dead link.
--}}
@php
    $heroVariant = $design->variant('hero');
    $imageUid = $data['background_image'] ?? null;
    $image = $imageUid && isset($assetsByUid[$imageUid]) ? $assetsByUid[$imageUid] : null;

    if ($image === null && ! empty($heroImageFallback)) {
        $image = $heroImageFallback;
    }

    $ctaResolver = app(\App\Library\Website\Design\WebsiteCtaResolver::class);
    $primary = $ctaResolver->sectionCta($data['primary_cta'] ?? null, $siteCta, $pageUrls ?? [], str_starts_with((string) $design->key, 'reference-'));
    $secondaryUrl = $ctaResolver->resolveLink(trim((string) ($data['secondary_cta']['url'] ?? '')), $pageUrls ?? []);
    $secondary = $secondaryUrl !== '' ? array_merge($data['secondary_cta'], ['url' => $secondaryUrl]) : null;
    $isSplit = in_array($heroVariant, ['split', 'split-soft', 'editorial-split'], true) && $image !== null;
    $isEditorial = $heroVariant === 'editorial-split';
    // Owner-chosen focal point of the hero photo (questionnaire `hero_focus`); only a fixed vocabulary reaches the style attribute.
    $heroFocus = in_array($data['image_focus'] ?? null, ['center', 'top', 'bottom', 'left', 'right'], true) ? $data['image_focus'] : null;
@endphp
<section class="wd-hero wd-hero-{{ $heroVariant }} @if ($image) wd-hero-photo @else wd-hero-typographic @endif @if (! $isHomePage) wd-hero-inner-page @endif @if (! empty($data['compact'])) wd-hero-compact @endif @if ($isSplit) wd-hero-is-split @endif"
    data-testid="site-hero" @if ($heroFocus) style="--wd-hero-focus: {{ $heroFocus === 'center' ? 'center' : 'center ' . $heroFocus }};" @endif>
    @if ($image && $heroVariant === 'fullbleed')
        {{-- A decorative full-bleed photo: eager, high priority, sized by the viewport. --}}
        {{ \App\Library\Website\Media\ResponsiveImage::tag($image, '100vw', ['eager' => true, 'priority' => true, 'class' => 'wd-hero-bg', 'alt' => '']) }}
    @endif
    <div class="website-container wd-hero-grid">
        <div class="wd-hero-copy">
            @if ($isEditorial && $isHomePage && trim((string) ($websiteMeta['name'] ?? '')) !== '')
                <p class="wd-hero-eyebrow">{{ $websiteMeta['name'] }}</p>
            @endif
            @if (! empty($data['icon']) && isset($assetsByUid[$data['icon']]))
                <div class="wd-hero-icon">{{ \App\Library\Website\Media\ResponsiveImage::tag($assetsByUid[$data['icon']], '120px', ['alt' => '']) }}</div>
            @endif
            @if (! empty($data['eyebrow']))
                <p class="wd-hero-tagline">{{ $data['eyebrow'] }}</p>
            @endif
            <h1 class="wd-hero-title">{{ $design->accentHeading($data['heading'] ?? '') }}</h1>
            @if (! empty($data['subheading']))
                {{-- An owner line break starts a new paragraph (their own wording is shown as typed). --}}
                @foreach (preg_split('/\R/u', (string) $data['subheading']) ?: [] as $subLine)
                    @if (trim($subLine) !== '')
                        <p class="wd-hero-sub">{{ trim($subLine) }}</p>
                    @endif
                @endforeach
            @endif
            @if (! empty($data['review_badge']['rating']))
                @php($heroBadge = $data['review_badge'])
            @endif
            @if ($primary || $secondary)
                <div class="wd-hero-ctas">
                    @if ($primary)
                        <a class="wd-btn wd-btn-primary wd-btn-lg" href="{{ $primary['url'] }}">{{ $primary['label'] }}</a>
                    @endif
                    @if ($secondary)
                        <a class="wd-btn wd-btn-secondary wd-btn-lg" href="{{ $secondary['url'] }}">{{ $secondary['label'] ?? '' }}</a>
                    @endif
                </div>
            @endif
            @if (! empty($heroBadge))
                {{-- Owner-entered rating only; never fetched from a review platform. --}}
                <p class="wd-hero-reviews" data-testid="hero-review-badge"><span class="wd-review-stars" aria-hidden="true">&#9733;&#9733;&#9733;&#9733;&#9733;</span> <span>{{ $heroBadge['rating'] }} &middot; powered by {{ $heroBadge['source'] ?? 'Google' }}</span></p>
            @endif
        </div>
        @if ($isEditorial)
            {{-- The editorial hero always keeps its second column: the owner's photo when there is one, else a composed green panel (never an empty frame). --}}
            <div class="wd-hero-media @if (! $image) wd-hero-media-plate @endif">
                @if ($image)
                    {{ \App\Library\Website\Media\ResponsiveImage::tag($image, '(min-width: 900px) 50vw, 100vw', ['eager' => true, 'priority' => true]) }}
                @endif
            </div>
        @elseif ($isSplit)
            <div class="wd-hero-media">
                {{ \App\Library\Website\Media\ResponsiveImage::tag($image, '(min-width: 900px) 480px, 100vw', ['eager' => true, 'priority' => true]) }}
            </div>
        @elseif ($image && $heroVariant === 'centered')
            <div class="wd-hero-media wd-hero-media-wide">
                {{ \App\Library\Website\Media\ResponsiveImage::tag($image, '(min-width: 1180px) 1116px, 100vw', ['eager' => true, 'priority' => true]) }}
            </div>
        @endif
    </div>
</section>
