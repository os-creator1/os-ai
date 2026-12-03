{{-- Website Component Library — testimonials (contract §7.2/§7.1). Explicitly authored content only — never sourced from any review platform. Plain escaped text only. --}}
<section class="website-section website-testimonials">
    @if (! empty($data['heading']))
        <h2 class="wd-section-title">{{ ($design ?? null) ? $design->sectionHeading((string) $data['heading']) : $data['heading'] }}</h2>
    @endif
    @if (! empty($data['intro']))
        <p class="wd-section-intro">{{ $data['intro'] }}</p>
    @endif
    @if (! empty($data['badge']['rating']))
        {{-- Owner-entered rating only (validated 1-5 / count); never fetched from or implied by a review platform. --}}
        <p class="wd-review-badge" data-testid="review-badge"><span class="wd-review-score">{{ $data['badge']['rating'] }}</span> <span class="wd-review-stars" aria-hidden="true">&#9733;&#9733;&#9733;&#9733;&#9733;</span> <span class="wd-review-meta">{{ $data['badge']['count'] }} {{ $data['badge']['source'] ?? 'Google' }} reviews</span></p>
    @endif
    @php($reviewBadge = ! empty($data['badge_image']) && is_string($data['badge_image']) ? ($assetsByUid[$data['badge_image']] ?? null) : null)
    <div class="website-testimonials-row @if ($reviewBadge) wd-has-review-image @endif">
    @if ($reviewBadge)
        <div class="wd-review-image">{{ \App\Library\Website\Media\ResponsiveImage::tag($reviewBadge, '260px', ['alt' => '']) }}</div>
    @endif
    <div class="website-testimonials-grid">
        @foreach (($data['items'] ?? []) as $item)
            <blockquote class="website-testimonial-card">
                @if (($design ?? null) && ($design->variants['accent_marked'] ?? false))
                    {{-- Luxury Photo Booth: five stars, then the review and its author in one paragraph. The stars are decoration; the rating is not claimed in text. --}}
                    <p class="wd-review-star-row" aria-hidden="true">&#11088;&#11088;&#11088;&#11088;&#11088;</p>
                    <p class="wd-review-text">{{ $item['quote'] ?? '' }} &ndash; {{ $item['author_name'] ?? '' }}</p>
                @else
                <p>&ldquo;{{ $item['quote'] ?? '' }}&rdquo;</p>
                <footer>
                    <strong>{{ $item['author_name'] ?? '' }}</strong>
                    @if (! empty($item['author_title']))
                        <span>{{ $item['author_title'] }}</span>
                    @endif
                </footer>
                @endif
            </blockquote>
        @endforeach
    </div>
    </div>
</section>
