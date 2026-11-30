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
@php($ctaPhoto = ! empty($data['image']) && is_string($data['image']) ? ($assetsByUid[$data['image']] ?? null) : null)
<section class="website-section website-cta @if ($design ?? null) wd-cta @endif @if ($ctaPhoto) wd-cta-has-photo @endif">
    @if ($ctaPhoto)
        {{-- Decorative photo tile of a promotional strip (the heading and the button carry the meaning). --}}
        <div class="wd-cta-photo">{{ \App\Library\Website\Media\ResponsiveImage::tag($ctaPhoto, '(min-width: 900px) 34vw, 100vw', ['alt' => '']) }}</div>
    @endif
    @php($ctaIcon = ! empty($data['icon']) && is_string($data['icon']) ? ($assetsByUid[$data['icon']] ?? null) : null)
    @if ($ctaIcon)
        {{-- The owner's small line-art mark above the heading: decorative (the heading carries the meaning). --}}
        <div class="wd-cta-icon">{{ \App\Library\Website\Media\ResponsiveImage::tag($ctaIcon, '120px', ['alt' => '']) }}</div>
    @endif
    <h2>{{ ($design ?? null) ? $design->sectionHeading((string) ($data['heading'] ?? '')) : ($data['heading'] ?? '') }}</h2>
    @if (! empty($data['body']))
        <p>{{ $data['body'] }}</p>
    @endif
    <div class="website-cta-buttons">
        @foreach ($buttons as $button)
            <a class="website-btn website-btn-primary @if ($design ?? null) wd-btn wd-btn-primary wd-btn-lg @endif" href="{{ $button['url'] }}">{{ $button['label'] }}</a>
        @endforeach
    </div>
</section>
