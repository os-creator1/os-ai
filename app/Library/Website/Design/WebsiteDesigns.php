<?php

namespace App\Library\Website\Design;

/**
 * Website V1 final — the registry of the four canonical designs.
 *
 * Template 1..4 are the four reference sites the product direction names, in
 * the order given:
 *  1. boothstothemax.com        -> "Bold Event"    (photo_booth_modern)
 *  2. kalebhillphotobooth.com   -> "Classic Gold"  (photo_booth_editorial)
 *  3. ritzybooths.com           -> "Midnight Gold" (photo_booth_luxury)
 *  4. greenbeltphotography.com  -> "Party Luxe"    (photo_booth_conversion)
 *
 * The stable `template_key`s are the existing website_templates rows, so no
 * data migration is needed and an already-created website keeps its template.
 * A published site resolves its design from the theme frozen in its revision
 * (`theme.header_variant`), so a later registry change never re-skins a live
 * site until its owner publishes again.
 */
final class WebsiteDesigns
{
    /** @var array<string, WebsiteDesign>|null */
    private static ?array $designs = null;

    public const DEFAULT_TEMPLATE_KEY = 'photo_booth_modern';

    /**
     * @return array<string, WebsiteDesign> keyed by template key
     */
    public static function all(): array
    {
        return self::$designs ??= self::build();
    }

    public static function forTemplateKey(?string $templateKey): ?WebsiteDesign
    {
        return $templateKey === null ? null : (self::all()[$templateKey] ?? self::optInDesigns()[$templateKey] ?? self::nicheDesigns()[$templateKey] ?? null);
    }

    /**
     * Resolves a design from what a render path actually has: a Website's
     * own template key (preview), or the theme frozen into a published
     * revision (public / custom domain). Null = a legacy, non-template site
     * that keeps the original generic chrome.
     *
     * @param  array<string, mixed>  $theme
     */
    public static function resolve(?string $templateKey, array $theme): ?WebsiteDesign
    {
        // The theme comes first: a published site renders from the theme
        // frozen into its revision, so switching the draft's template later
        // never re-skins the live site until the owner publishes again.
        $variant = (string) ($theme['header_variant'] ?? '');

        foreach (self::all() as $design) {
            if ($design->key === $variant) {
                return $design;
            }
        }

        foreach (self::optInDesigns() as $design) {
            if ($design->key === $variant) {
                return $design;
            }
        }

        return self::forTemplateKey($templateKey);
    }

    /** @var array<string, WebsiteDesign>|null */
    private static ?array $optIn = null;

    /**
     * Opt-in Photo Booth designs. They are NOT part of all() (the four canonical designs every existing site and test
     * enumerates) — a site only gets one when its owner picks that template, so Classic Gold & co. never change.
     * Their CSS is scoped to the design's own `key` (`.wd-emerald`).
     *
     * @return array<string, WebsiteDesign>
     */
    public static function optInDesigns(): array
    {
        return self::$optIn ??= [
            'photo_booth_emerald' => new WebsiteDesign(
                key: 'emerald',
                templateKey: 'photo_booth_emerald',
                number: 5,
                label: 'Emerald Gold',
                tagline: 'Deep green split hero with editorial serif headlines, muted gold, charcoal and cream. Photo cards, a numbered booking process and a compact footer.',
                bestFor: 'Photo booth businesses with several event types, service areas and real reviews who want a premium editorial look.',
                variants: [
                    'header' => 'split',
                    'hero' => 'editorial-split',
                    'services' => 'photo-cards',
                    'packages' => 'photo-cards',
                    'testimonials' => 'quotes',
                    'gallery' => 'grid',
                    'footer' => 'compact',
                    'accent' => 'none',
                ],
                tones: ['hero' => 'dark', 'trust_strip' => 'tint', 'services' => 'light', 'packages' => 'tint', 'gallery' => 'light', 'image_text' => 'tint', 'text' => 'light', 'testimonials' => 'light', 'cta' => 'accent', 'faq' => 'light', 'contact_details' => 'dark', 'form' => 'light', 'backdrops' => 'tint', 'custom_section' => 'tint'],
                homeOrder: ['hero', 'trust_strip', 'services', 'image_text', 'text', 'gallery', 'backdrops', 'testimonials', 'faq', 'cta', 'contact_details'],
                swatch: ['#18251f', '#b89457'],
                announcementBar: true,
                roleTones: ['events' => 'light', 'booths' => 'tint', 'process' => 'dark', 'advantages' => 'light', 'areas' => 'light'],
            ),
        ] + self::referenceDesigns();
    }

    /**
     * Three opt-in, deterministic photo booth reference families. Their visual
     * base is reused only for supported components; each has its own frozen
     * template identity and explicit authored home-section sequence. Existing
     * sites retain the original four designs (and Emerald) unchanged.
     *
     * These are NOT a claim of screenshot parity. The reference-specific
     * layout and image slots are owned by PhotoBoothBlueprint and require
     * real customer-approved uploads before visual acceptance.
     *
     * @return array<string, WebsiteDesign>
     */
    private static function referenceDesigns(): array
    {
        $base = self::all();
        $specs = [
            'photo_booth_reference_kaleb' => [
                'photo_booth_modern', 'reference-kaleb', 6,
                'Luxury Photo Booth', 'Black and gold, cinematic photo hero, features and full event gallery.',
                'Photo booth rentals highlighting an immersive event experience.',
                ['#232323', '#fac815'],
            ],
            'photo_booth_reference_booths' => [
                'photo_booth_modern', 'reference-booths', 7,
                'Event Spotlight', 'Deep blue, event-first imagery, booth features and a prominent inquiry funnel.',
                'Photo booth rentals selling weddings, parties and corporate experiences.',
                ['#061633', '#188bf6'],
            ],
            'photo_booth_reference_greenbelt' => [
                'photo_booth_conversion', 'reference-greenbelt', 8,
                'Party Editorial', 'Plum and peach, strong headings, event cards, package tiers and brand activations.',
                'Photo booth rentals with real package pricing and corporate-event offerings.',
                ['#2a1d45', '#f4a28f'],
            ],
        ];

        $out = [];

        foreach ($specs as $templateKey => [$from, $key, $number, $label, $tagline, $bestFor, $swatch]) {
            $design = $base[$from];
            // Measured structure differences from the shared visual base: Kaleb's hero is a split (copy left, photo right)
            // on a light field; its feature band below stays dark.
            $variantOverrides = $templateKey === 'photo_booth_reference_kaleb' ? ['hero' => 'split', 'accent_titles' => true, 'accent_marked' => true, 'preserve_renditions' => true] : [];
            $toneOverrides = $templateKey === 'photo_booth_reference_kaleb' ? ['hero' => 'light'] : [];
            $out[$templateKey] = new WebsiteDesign(
                key: $key,
                templateKey: $templateKey,
                number: $number,
                label: $label,
                tagline: $tagline,
                bestFor: $bestFor,
                variants: $variantOverrides + $design->variants + ['visual_base' => $design->key, 'home_sequence' => 'authored'],
                tones: $toneOverrides + $design->tones,
                homeOrder: $design->homeOrder,
                swatch: $swatch,
                announcementBar: $design->announcementBar,
            );
        }

        return $out;
    }

    /**
     * @return array<string, WebsiteDesign>
     */
    private static function build(): array
    {
        $designs = [
            'photo_booth_modern' => new WebsiteDesign(
                key: 'modern',
                templateKey: 'photo_booth_modern',
                number: 1,
                label: 'Bold Event',
                tagline: 'Navy and gold. A full-width photo hero, big uppercase headlines and one clear booking button.',
                bestFor: 'Weddings, corporate events and a polished, confident first impression.',
                variants: [
                    'header' => 'split',
                    'hero' => 'fullbleed',
                    'services' => 'tiles',
                    'packages' => 'ruled',
                    'testimonials' => 'plain',
                    'gallery' => 'grid',
                    'footer' => 'columns',
                    'accent' => 'bold',
                ],
                tones: ['hero' => 'dark', 'services' => 'light', 'packages' => 'tint', 'gallery' => 'light', 'image_text' => 'light', 'text' => 'light', 'testimonials' => 'dark', 'cta' => 'accent', 'faq' => 'light', 'contact_details' => 'dark', 'form' => 'light', 'backdrops' => 'light', 'custom_section' => 'light'],
                homeOrder: ['hero', 'services', 'gallery', 'backdrops', 'image_text', 'text', 'cta', 'testimonials', 'faq', 'contact_details'],
                swatch: ['#061633', '#fac815'],
                announcementBar: true,
            ),
            'photo_booth_editorial' => new WebsiteDesign(
                key: 'editorial',
                templateKey: 'photo_booth_editorial',
                number: 2,
                label: 'Classic Gold',
                tagline: 'Clean white, black and gold. A centered logo, elegant serif headlines and calm, spacious sections.',
                bestFor: 'Elegant events and a refined, trustworthy look.',
                variants: [
                    'header' => 'centered',
                    'hero' => 'centered',
                    'services' => 'rows',
                    'packages' => 'hairline',
                    'testimonials' => 'plain',
                    'gallery' => 'strip',
                    'footer' => 'centered',
                    'accent' => 'serif',
                ],
                tones: ['hero' => 'light', 'services' => 'light', 'packages' => 'tint', 'gallery' => 'light', 'image_text' => 'light', 'text' => 'light', 'testimonials' => 'light', 'cta' => 'dark', 'faq' => 'light', 'contact_details' => 'dark', 'form' => 'light', 'backdrops' => 'light', 'custom_section' => 'light'],
                homeOrder: ['hero', 'image_text', 'text', 'services', 'gallery', 'backdrops', 'cta', 'testimonials', 'faq', 'contact_details'],
                swatch: ['#ffffff', '#fac815'],
                announcementBar: true,
            ),
            'photo_booth_luxury' => new WebsiteDesign(
                key: 'luxury',
                templateKey: 'photo_booth_luxury',
                number: 3,
                label: 'Midnight Gold',
                tagline: 'Near-black with one champagne-gold accent, rounded pill buttons and a sticky header.',
                bestFor: 'Upscale, premium-feeling brands.',
                variants: [
                    'header' => 'sticky',
                    'hero' => 'split',
                    'services' => 'stacked',
                    'packages' => 'cards',
                    'testimonials' => 'cards',
                    'gallery' => 'masonry',
                    'footer' => 'midnight',
                    'accent' => 'serif',
                ],
                tones: ['hero' => 'dark', 'services' => 'dark', 'packages' => 'tint', 'gallery' => 'dark', 'image_text' => 'tint', 'text' => 'dark', 'testimonials' => 'light', 'cta' => 'accent', 'faq' => 'tint', 'contact_details' => 'dark', 'form' => 'dark', 'backdrops' => 'dark', 'custom_section' => 'dark'],
                homeOrder: ['hero', 'image_text', 'services', 'text', 'testimonials', 'gallery', 'backdrops', 'cta', 'faq', 'contact_details'],
                swatch: ['#0a0a0a', '#d9a520'],
                announcementBar: false,
            ),
            'photo_booth_conversion' => new WebsiteDesign(
                key: 'conversion',
                templateKey: 'photo_booth_conversion',
                number: 4,
                label: 'Party Luxe',
                tagline: 'Lavender and peach with a deep plum and coral accent. Heavy headlines, a floating pill menu and event-style tiles.',
                bestFor: 'Parties, celebrations and an approachable, high-energy brand.',
                variants: [
                    'header' => 'pill',
                    'hero' => 'split-soft',
                    'services' => 'event-tiles',
                    'packages' => 'pop',
                    'testimonials' => 'cards',
                    'gallery' => 'masonry',
                    'footer' => 'soft',
                    'accent' => 'light-contrast',
                ],
                tones: ['hero' => 'tint', 'services' => 'dark', 'packages' => 'light', 'gallery' => 'light', 'image_text' => 'tint', 'text' => 'light', 'testimonials' => 'dark', 'cta' => 'accent', 'faq' => 'tint', 'contact_details' => 'light', 'form' => 'tint', 'backdrops' => 'light', 'custom_section' => 'tint'],
                homeOrder: ['hero', 'services', 'image_text', 'testimonials', 'cta', 'gallery', 'backdrops', 'text', 'faq', 'contact_details'],
                swatch: ['#2a1d45', '#f4a28f'],
                announcementBar: true,
            ),
        ];

        return $designs;
    }

    /** @var array<string, WebsiteDesign>|null */
    private static ?array $niche = null;

    /**
     * Designs that belong to one niche's templates. They are not part of all() (the four canonical designs), only
     * reachable by their own template key.
     *
     * @return array<string, WebsiteDesign>
     */
    private static function nicheDesigns(): array
    {
        return self::$niche ??= array_merge(self::dogBoardingDesigns(self::all()), self::tutoringDesigns(self::all()));
    }

    /**
     * The Dog Boarding templates reuse the three CSS-backed structural designs (the stylesheet is scoped to the design
     * `key`, so no new CSS is needed) under their own template keys, labels and warm swatches. Layout variants, tones and
     * home order are inherited; a template's own colours come from its theme tokens (WebsiteTemplateSeeder).
     *
     * @param  array<string, WebsiteDesign>  $base
     * @return array<string, WebsiteDesign>
     */
    private static function dogBoardingDesigns(array $base): array
    {
        $specs = [
            'dog_boarding_warm' => ['photo_booth_editorial', 1, 'Warm Kennel', 'Cream and clay with calm serif headlines and a centered logo. Spacious and reassuring.', 'Family-style boarding and owners who want a calm, homely feel.', ['#fbf6ef', '#b45309']],
            'dog_boarding_fresh' => ['photo_booth_modern', 2, 'Fresh Field', 'Deep green and sunshine with a full-width photo hero and one clear request button.', 'Facilities with outdoor space and active daycare.', ['#14532d', '#facc15']],
            'dog_boarding_playful' => ['photo_booth_conversion', 3, 'Happy Tails', 'Soft sky and coral with rounded tiles and a floating menu. Friendly and bright.', 'Daycare-led and puppy-focused businesses.', ['#1e3a5f', '#fb7185']],
        ];

        $out = [];

        foreach ($specs as $templateKey => [$from, $number, $label, $tagline, $bestFor, $swatch]) {
            $d = $base[$from];
            $out[$templateKey] = new WebsiteDesign(
                key: $d->key,
                templateKey: $templateKey,
                number: $number,
                label: $label,
                tagline: $tagline,
                bestFor: $bestFor,
                variants: $d->variants,
                tones: $d->tones,
                homeOrder: array_values(array_diff($d->homeOrder, ['backdrops'])),
                swatch: $swatch,
                announcementBar: $d->announcementBar,
            );
        }

        return $out;
    }

    /**
     * The Tutoring templates: the four structural designs under their own template keys, labels and swatches. Layout
     * variants, tones and home order are inherited (the backdrop band is a Photo Booth feature, so it is dropped).
     *
     * @param  array<string, WebsiteDesign>  $base
     * @return array<string, WebsiteDesign>
     */
    private static function tutoringDesigns(array $base): array
    {
        $specs = [
            'tutoring_modern' => ['photo_booth_modern', 1, 'Bold Scholar', 'Navy and amber with a full-width hero, big headlines and one clear inquiry button.', 'Tutoring centres that want a confident, energetic look.', ['#0f2a5c', '#f59e0b']],
            'tutoring_editorial' => ['photo_booth_editorial', 2, 'Classic Study', 'Clean white and deep blue with a centered logo and calm serif headlines.', 'Established tutors and exam-preparation specialists.', ['#ffffff', '#1d4ed8']],
            'tutoring_luxury' => ['photo_booth_luxury', 3, 'Midnight Scholar', 'Dark navy with gold accents and refined type.', 'Premium one-on-one and exam coaching.', ['#0b1220', '#d4a017']],
            'tutoring_conversion' => ['photo_booth_conversion', 4, 'Bright Minds', 'Soft sky and warm coral with rounded tiles and a floating menu.', 'Friendly, family-focused tutoring.', ['#1e3a5f', '#fb7185']],
        ];

        $out = [];

        foreach ($specs as $templateKey => [$from, $number, $label, $tagline, $bestFor, $swatch]) {
            $d = $base[$from];
            $out[$templateKey] = new WebsiteDesign(
                key: $d->key,
                templateKey: $templateKey,
                number: $number,
                label: $label,
                tagline: $tagline,
                bestFor: $bestFor,
                variants: $d->variants,
                tones: $d->tones,
                homeOrder: array_values(array_diff($d->homeOrder, ['backdrops'])),
                swatch: $swatch,
                announcementBar: $d->announcementBar,
            );
        }

        return $out;
    }
}
