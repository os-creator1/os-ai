{{--
    Website Component Library — cta (contract §7.2). Plain escaped text only.
    A button written at generation time is kept only when it truly points
    somewhere; otherwise the site's resolved CTA is used, and with neither,
    no button is rendered (never a dead link).
--}}
@php
    $resolver = app(\App\Library\Website\Design\WebsiteCtaResolver::class);
    $buttons = collect($data['buttons'] ?? [])
        ->map(fn ($button) => $resolver->sectionCta($button, $siteCta ?? null, $pageUrls ?? [], isset($design) && str_starts_with((string) $design->key, 'reference-')))
        ->filter()
        ->unique('url')
        ->values();
@endphp
@php
    // `image` is the tile of a promotional strip, except on a call-to-action that carries a `ref` of `closing`, where it is the band's background photo.
    $ctaImage = ! empty($data['image']) && is_string($data['image']) ? ($assetsByUid[$data['image']] ?? null) : null;
    $isClosingBand = ($data['ref'] ?? null) === 'closing';
    $ctaPhoto = $isClosingBand ? null : $ctaImage;
    $ctaBackdrop = $isClosingBand ? $ctaImage : null;
    $stripPhotos = collect((array) ($data['strip_images'] ?? []))->map(fn ($uid) => is_string($uid) ? ($assetsByUid[$uid] ?? null) : null)->filter()->values();
@endphp
<section class="website-section website-cta @if ($design ?? null) wd-cta @endif @if ($ctaPhoto) wd-cta-has-photo @endif @if ($ctaBackdrop) wd-cta-has-backdrop @endif">
    @if ($ctaBackdrop)
        {{-- The owner's closing-band photo, behind the heading (decorative). --}}
        <div class="wd-cta-backdrop" aria-hidden="true">{{ \App\Library\Website\Media\ResponsiveImage::tag($ctaBackdrop, '100vw', ['alt' => '']) }}</div>
    @endif
    @if ($ctaPhoto)
        {{-- Decorative photo tile of a promotional strip (the heading and the button carry the meaning). --}}
        <div class="wd-cta-photo">{{ \App\Library\Website\Media\ResponsiveImage::tag($ctaPhoto, '(min-width: 900px) 34vw, 100vw', ['alt' => '']) }}</div>
    @endif
    @php($ctaIcon = ! empty($data['icon']) && is_string($data['icon']) ? ($assetsByUid[$data['icon']] ?? null) : null)
    @if ($ctaIcon)
        {{-- The owner's small line-art mark above the heading: decorative (the heading carries the meaning). --}}
        <div class="wd-cta-icon">{{ \App\Library\Website\Media\ResponsiveImage::tag($ctaIcon, '120px', ['alt' => '']) }}</div>
    @endif
    @if (! empty($data['eyebrow']))
        <p class="wd-cta-eyebrow">{{ $data['eyebrow'] }}</p>
    @endif
    <h2>{{ ($design ?? null) ? $design->sectionHeading((string) ($data['heading'] ?? '')) : ($data['heading'] ?? '') }}</h2>
    @if (! empty($data['body']))
        {{-- The owner's paragraphs (separated by a blank line) are separate paragraphs; a body without one renders exactly as before. --}}
        @foreach (preg_split('/\R{2,}/u', trim((string) $data['body'])) ?: [] as $paragraph)
            @if (trim($paragraph) !== '')
                <p @if (($data['body_size'] ?? null) === 'compact') class="wd-cta-body-compact" @endif>{{ trim($paragraph) }}</p>
            @endif
        @endforeach
    @endif
    @if ($stripPhotos->isNotEmpty())
        {{-- The owner's own event photos under the heading (decorative: the heading and button carry the meaning). --}}
        <div class="wd-cta-strip">
            @foreach ($stripPhotos as $stripPhoto)
                {{ \App\Library\Website\Media\ResponsiveImage::tag($stripPhoto, '(min-width: 900px) 267px, 50vw', ['alt' => '']) }}
            @endforeach
        </div>
    @endif
    <div class="website-cta-buttons">
        @foreach ($buttons as $button)
            <a class="website-btn website-btn-primary @if ($design ?? null) wd-btn wd-btn-primary wd-btn-lg @endif" href="{{ $button['url'] }}">{{ $button['label'] }}@if ($isClosingBand && $loop->first && ! empty($data['note']))<span class="wd-btn-note">{{ $data['note'] }}</span>@endif</a>
        @endforeach
    </div>
</section>
