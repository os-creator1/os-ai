<?php

namespace Database\Seeders;

use App\Models\WebsiteTemplate;
use Illuminate\Database\Seeder;

/**
 * Website Generator + Local SEO Completion. Seeds the exact four
 * operator-owned visual templates the product direction requires.
 * Internal `key`s are stable and customer-invisible; `display_name` is
 * neutral and customer-friendly (never a competitor's name).
 *
 * Website V1 final — the four templates ARE the four canonical designs
 * (App\Library\Website\Design\WebsiteDesigns), Template 1..4 in order, each
 * translating the visual grammar of one named reference site into an
 * original design (header layout, hero, section rhythm, typography,
 * packages/services presentation, footer) — never their copy, photos,
 * logos, reviews, markup or CSS. The seeded `theme` carries only the
 * design's own default colours; the layout itself lives in the design.
 * See docs/automation/WEBSITE-TEMPLATES-V1.md for the exact mapping.
 *
 * `page_manifest.pages` lists every page TYPE a template supports and
 * which of the 10 existing WebsiteSectionType values that type may use
 * — WebsitePageStrategy (not this manifest) decides how many actual
 * pages of each type a given Business gets (one per real service, one
 * per eligible real location, etc.).
 */
class WebsiteTemplateSeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::templates() as $attributes) {
            WebsiteTemplate::updateOrCreate(['key' => $attributes['key']], $attributes);
        }
    }

    /** Upserts only one niche's templates (a niche seed never rewrites another niche's rows). */
    public function runForNiche(string $nicheKey): void
    {
        foreach (self::nicheTemplates() as $attributes) {
            if (($attributes['niche_key'] ?? null) === $nicheKey) {
                WebsiteTemplate::updateOrCreate(['key' => $attributes['key']], $attributes);
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function templates(): array
    {
        $manifest = self::sharedPageManifest();

        return self::photoBoothTemplates($manifest);
    }

    /**
     * Templates that belong to one niche and are installed only by that niche's own seed (blueprint:seed-niche), so the
     * default seed and every Photo Booth site keep exactly the four templates they always had.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function nicheTemplates(): array
    {
        $manifest = self::sharedPageManifest();

        return array_merge(self::dogBoardingTemplates($manifest), self::tutoringTemplates($manifest));
    }

    /**
     * Tutoring looks: the four structural designs every niche shares (modern, editorial, luxury, conversion), under the
     * niche's own template keys and calm school-friendly colours. Same SEO page manifest; only the theme tokens differ.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function tutoringTemplates(array $manifest): array
    {
        $make = fn (string $key, string $name, string $description, string $font, string $primary, string $secondary, string $button, string $width, string $variant) => [
            'key' => $key,
            'niche_key' => 'tutoring_exam_prep',
            'display_name' => $name,
            'description' => $description,
            'theme' => [
                'font' => $font,
                'primary_color' => $primary,
                'secondary_color' => $secondary,
                'button_style' => $button,
                'content_width' => $width,
                'header_variant' => $variant,
                'footer_variant' => $variant,
            ],
            'page_manifest' => $manifest,
            'manifest_version' => 1,
            'is_active' => true,
        ];

        return [
            $make('tutoring_modern', 'Bold Scholar', 'Navy and amber with a full-width hero, big headlines and one clear inquiry button.', 'system', '#f59e0b', '#0f2a5c', 'rounded', '1160px', 'modern'),
            $make('tutoring_editorial', 'Classic Study', 'Clean white and deep blue with a centered logo, serif headlines and calm, spacious sections.', 'serif', '#1d4ed8', '#1b1b1b', 'solid', '1000px', 'editorial'),
            $make('tutoring_luxury', 'Midnight Scholar', 'Dark navy with gold accents and refined type for a premium, focused feel.', 'system', '#d4a017', '#0b1220', 'pill', '1120px', 'luxury'),
            $make('tutoring_conversion', 'Bright Minds', 'Soft sky and warm coral with rounded tiles and a floating menu. Friendly and bright.', 'system', '#fb7185', '#1e3a5f', 'pill', '1120px', 'conversion'),
        ];
    }

    /**
     * Dog Boarding looks. They share the one SEO page-type manifest (SEO architecture never depends on the chosen
     * template) and reuse the CSS-backed structural designs; only the theme tokens differ.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function dogBoardingTemplates(array $manifest): array
    {
        $make = fn (string $key, string $name, string $description, string $font, string $primary, string $secondary, string $button, string $width, string $variant) => [
            'key' => $key,
            'niche_key' => 'dog_boarding',
            'display_name' => $name,
            'description' => $description,
            'theme' => [
                'font' => $font,
                'primary_color' => $primary,
                'secondary_color' => $secondary,
                'button_style' => $button,
                'content_width' => $width,
                'header_variant' => $variant,
                'footer_variant' => $variant,
            ],
            'page_manifest' => $manifest,
            'manifest_version' => 1,
            'is_active' => true,
        ];

        return [
            $make('dog_boarding_warm', 'Warm Kennel', 'Cream and clay with calm serif headlines. A reassuring, homely look for family-style boarding.', 'serif', '#b45309', '#3b2a1a', 'solid', '1000px', 'editorial'),
            $make('dog_boarding_fresh', 'Fresh Field', 'Deep green and sunshine with a full-width photo hero. Suits outdoor space and active daycare.', 'system', '#facc15', '#14532d', 'rounded', '1160px', 'modern'),
            $make('dog_boarding_playful', 'Happy Tails', 'Sky and coral with rounded tiles and a floating menu. Bright and friendly for daycare and puppies.', 'system', '#fb7185', '#1e3a5f', 'pill', '1120px', 'conversion'),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function photoBoothTemplates(array $manifest): array
    {
        return [
            [
                'key' => 'photo_booth_modern',
                'niche_key' => 'photo_booth_service',
                'display_name' => 'Bold Event',
                'description' => 'Navy and gold with a full-width photo hero, big uppercase headlines and one clear booking button.',
                'theme' => [
                    'font' => 'system',
                    'primary_color' => '#fac815',
                    'secondary_color' => '#061633',
                    'button_style' => 'rounded',
                    'content_width' => '1160px',
                    'header_variant' => 'modern',
                    'footer_variant' => 'modern',
                ],
                'page_manifest' => $manifest,
                'manifest_version' => 1,
                'is_active' => true,
            ],
            [
                'key' => 'photo_booth_editorial',
                'niche_key' => 'photo_booth_service',
                'display_name' => 'Classic Gold',
                'description' => 'Clean white, black and gold with a centered logo, elegant serif headlines and calm, spacious sections.',
                'theme' => [
                    'font' => 'serif',
                    'primary_color' => '#fac815',
                    'secondary_color' => '#1b1b1b',
                    'button_style' => 'outline',
                    'content_width' => '1000px',
                    'header_variant' => 'editorial',
                    'footer_variant' => 'editorial',
                ],
                'page_manifest' => $manifest,
                'manifest_version' => 1,
                'is_active' => true,
            ],
            [
                'key' => 'photo_booth_luxury',
                'niche_key' => 'photo_booth_service',
                'display_name' => 'Midnight Gold',
                'description' => 'Near-black with one champagne-gold accent, rounded pill buttons, a sticky header and tiered package cards.',
                'theme' => [
                    'font' => 'display',
                    'primary_color' => '#d9a520',
                    'secondary_color' => '#09090b',
                    'button_style' => 'pill',
                    'content_width' => '1080px',
                    'header_variant' => 'luxury',
                    'footer_variant' => 'luxury',
                ],
                'page_manifest' => $manifest,
                'manifest_version' => 1,
                'is_active' => true,
            ],
            [
                'key' => 'photo_booth_conversion',
                'niche_key' => 'photo_booth_service',
                'display_name' => 'Party Luxe',
                'description' => 'Lavender and peach with a deep plum and coral accent, heavy headlines, a floating pill menu and event-style tiles.',
                'theme' => [
                    'font' => 'system',
                    'primary_color' => '#f4a28f',
                    'secondary_color' => '#2a1d45',
                    'button_style' => 'solid',
                    'content_width' => '1120px',
                    'header_variant' => 'conversion',
                    'footer_variant' => 'conversion',
                ],
                'page_manifest' => $manifest,
                'manifest_version' => 1,
                'is_active' => true,
            ],
            [
                'key' => 'photo_booth_emerald',
                'niche_key' => 'photo_booth_service',
                'display_name' => 'Emerald Gold',
                'description' => 'Deep green split hero with editorial serif headlines, muted gold and cream, photo event cards, a numbered booking process and a compact footer.',
                'theme' => [
                    'font' => 'serif',
                    'primary_color' => '#b89457',
                    'secondary_color' => '#18251f',
                    'button_style' => 'solid',
                    'content_width' => '1160px',
                    'header_variant' => 'emerald',
                    'footer_variant' => 'emerald',
                ],
                'page_manifest' => $manifest,
                'manifest_version' => 1,
                'is_active' => true,
            ],
            ...self::referencePhotoBoothTemplates($manifest),
        ];
    }

    /** The three opt-in reference Photo Booth template keys (the only rows the additive installer may create). */
    public const REFERENCE_KEYS = ['photo_booth_reference_kaleb', 'photo_booth_reference_booths', 'photo_booth_reference_greenbelt'];

    /**
     * The three reference definitions, from the SAME single source the full seed uses (no second copy).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function referenceTemplates(): array
    {
        return self::referencePhotoBoothTemplates(self::sharedPageManifest());
    }

    /**
     * Opt-in reference layouts, additive to existing templates. No existing
     * template or published revision changes as a result of seeding.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function referencePhotoBoothTemplates(array $manifest): array
    {
        $specs = [
            ['photo_booth_reference_kaleb', 'Luxury Photo Booth', 'Cinematic black and gold; real booth features, gallery and reviews.', '#fac815', '#232323', 'reference-kaleb', 'serif'],
            ['photo_booth_reference_booths', 'Event Spotlight', 'Deep blue event-first layout with booth features and event imagery.', '#188bf6', '#061633', 'reference-booths', 'system'],
            ['photo_booth_reference_greenbelt', 'Party Editorial', 'Plum and peach; event cards, package tiers and corporate experiences.', '#f4a28f', '#2a1d45', 'reference-greenbelt', 'system'],
        ];

        return array_map(static fn (array $spec): array => [
            'key' => $spec[0],
            'niche_key' => 'photo_booth_service',
            'display_name' => $spec[1],
            'description' => $spec[2],
            'theme' => [
                'font' => $spec[6],
                'primary_color' => $spec[3],
                'secondary_color' => $spec[4],
                'button_style' => 'solid',
                'content_width' => '1160px',
                'header_variant' => $spec[5],
                'footer_variant' => $spec[5],
            ],
            'page_manifest' => $manifest,
            'manifest_version' => 1,
            'is_active' => true,
        ], $specs);
    }

    /**
     * SEO architecture must not depend on which template a customer
     * picked (task instruction) — all four templates therefore share
     * the exact same page-type/section-type manifest; only `theme`
     * differs between them.
     */
    private static function sharedPageManifest(): array
    {
        return [
            'pages' => [
                ['page_type' => 'home', 'is_home' => true, 'allowed_section_types' => ['hero', 'services', 'image_text', 'testimonials', 'faq', 'cta', 'contact_details', 'gallery'], 'default_section_order' => ['hero', 'services', 'image_text', 'testimonials', 'faq', 'cta', 'contact_details']],
                ['page_type' => 'services_overview', 'is_home' => false, 'allowed_section_types' => ['hero', 'services', 'cta', 'contact_details'], 'default_section_order' => ['hero', 'services', 'contact_details']],
                ['page_type' => 'service_detail', 'is_home' => false, 'allowed_section_types' => ['hero', 'text', 'image_text', 'services', 'testimonials', 'faq', 'cta', 'contact_details', 'gallery', 'backdrops'], 'default_section_order' => ['hero', 'text', 'image_text', 'faq', 'cta', 'contact_details']],
                // An event type the owner described (weddings, corporate events, parties): the occasion someone is hiring for.
                ['page_type' => 'event_detail', 'is_home' => false, 'allowed_section_types' => ['hero', 'text', 'image_text', 'services', 'testimonials', 'faq', 'cta', 'contact_details', 'gallery', 'backdrops'], 'default_section_order' => ['hero', 'text', 'services', 'testimonials', 'faq', 'cta', 'contact_details']],
                ['page_type' => 'packages', 'is_home' => false, 'allowed_section_types' => ['hero', 'services', 'cta', 'contact_details'], 'default_section_order' => ['hero', 'services', 'contact_details']],
                ['page_type' => 'about', 'is_home' => false, 'allowed_section_types' => ['hero', 'text', 'testimonials', 'contact_details'], 'default_section_order' => ['hero', 'text', 'testimonials', 'contact_details']],
                ['page_type' => 'faq', 'is_home' => false, 'allowed_section_types' => ['hero', 'faq', 'contact_details'], 'default_section_order' => ['hero', 'faq', 'contact_details']],
                ['page_type' => 'gallery', 'is_home' => false, 'allowed_section_types' => ['hero', 'gallery', 'cta', 'contact_details'], 'default_section_order' => ['hero', 'gallery', 'contact_details']],
                ['page_type' => 'contact', 'is_home' => false, 'allowed_section_types' => ['hero', 'contact_details', 'form'], 'default_section_order' => ['hero', 'contact_details', 'form']],
                ['page_type' => 'location', 'is_home' => false, 'allowed_section_types' => ['hero', 'text', 'services', 'faq', 'cta', 'contact_details', 'gallery', 'backdrops'], 'default_section_order' => ['hero', 'text', 'services', 'faq', 'contact_details']],
                // Website Builder redesign — only planned when the Business
                // has at least one real BusinessBackdrop (WebsitePageStrategy::
                // backdropsEligible()); the 'backdrops' section itself is
                // always built server-side, never by AI.
                ['page_type' => 'backdrops', 'is_home' => false, 'allowed_section_types' => ['hero', 'backdrops', 'cta', 'contact_details'], 'default_section_order' => ['hero', 'backdrops', 'contact_details']],
                // Website Builder redesign — only planned when the owner's
                // questionnaire answers included one; the 'custom_section'
                // content itself is applied server-side from that answer,
                // never written by the main guided-generation AI call.
                ['page_type' => 'custom_section', 'is_home' => false, 'allowed_section_types' => ['hero', 'custom_section', 'cta', 'contact_details'], 'default_section_order' => ['hero', 'custom_section', 'contact_details']],
                // An owner-written legal document (privacy policy, terms): a title, then the document exactly as the owner wrote it. Only
                // planned when the owner supplied the document; the platform never writes legal text.
                ['page_type' => 'legal', 'is_home' => false, 'allowed_section_types' => ['hero', 'text', 'contact_details'], 'default_section_order' => ['hero', 'text', 'contact_details']],
            ],
        ];
    }
}
