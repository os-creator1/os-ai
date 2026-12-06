<?php

namespace Tests\Support\WebsiteAcceptance;

/**
 * The wizard inputs for the customer site "Modern Moments Studios" (business "MB Jazmin medija", Orlando, FL), poured into the Kaleb template
 * with only the colours changed to the customer's own theme. Same shape as KalebReferenceInputs; read by `website:seed-kaleb --inputs=ModernMoments`.
 *
 * WHAT IS FILLED IN: only what the owner's handoff states (business, place, theme, the pages and how they map onto wizard answers).
 * WHAT IS NOT: the customer's own words and photo file names. They have to be captured from https://modernmomentsstudios.com (and its theocdn.com
 * images) and written into this class, modern-moments-pages.json and a SHA256SUMS folder; nothing here is invented. Until then {@see missingCopy()}
 * lists every empty required field, and the seed command refuses `--apply` while that list is not empty.
 *
 * Mapping (wizard answer ← live page):
 *   booth_services (a service page each) ← the six experiences under /experiences: branded-photo, ai-brand-activations, robotic-portraits,
 *                                           glam-portraits, 360-video, self-service
 *   event_types                          ← /brand-activations (Brand Activations) and /weddings (Weddings & Social)
 *   service_area_cities                  ← one area, Orlando, FL
 *   testimonials                         ← none: the live site has no reviews, so the section stays empty
 *   pricing_strategy=custom_quote, primary_cta=quote_request ("Request a proposal", through the business's forms deployment)
 *   /investment text → FAQ / about as fits; /faq → faq; /privacy and /terms → legal; /portfolio → gallery; /about → about; /contact → contact page
 * The "Powered by theo.site" badge (the one image on theosite.nyc3.cdn.digitaloceanspaces.com) is skipped.
 */
final class ModernMomentsReferenceInputs
{
    public const BUSINESS_UID = '6af19425c55ca';

    public const LIVE_SITE = 'https://modernmomentsstudios.com';

    /** The customer's theme: navy, gold, cream. Everything else about the look is the template's. */
    public const THEME = [
        'brand_color' => '#C59A54',
        'secondary_brand_color' => '#06111E',
        'dark_bg_color' => '#06111E',
        'footer_bg_color' => '#06111E',
        'announce_bg_color' => '#06111E',
        'tint_color' => '#F6F4ED',
        'text_color' => '#06111E',
        'header_bg_color' => '#F6F4ED',
        'page_bg_color' => '#F6F4ED',
    ];

    /** @return array<string, mixed> */
    public static function all(): array
    {
        $copy = self::copyFile();

        return [
            'business' => ['name' => 'Modern Moments Studios'] + (array) ($copy['business'] ?? []),
            'location' => ['city' => 'Orlando', 'region' => 'FL', 'country_code' => 'US'],
            'cities' => ['Orlando, FL'],
            'theme' => self::THEME,
            'pricing_strategy' => 'custom_quote',
            'primary_cta' => 'quote_request',
            'brand_personality' => 'elegant',
            // Which fields the contact form asks is the business's own forms deployment; the wizard answer only lists what the page offers.
            'contact_form_fields' => ['name', 'email', 'phone', 'event_date', 'event_type', 'event_location', 'message'],
            'copy' => (array) ($copy['copy'] ?? []),
            'about' => (string) ($copy['about'] ?? ''),
            'booths' => self::booths((array) ($copy['booths'] ?? [])),
            'events' => self::events((array) ($copy['events'] ?? [])),
            'testimonials' => [],
            'faq' => (array) ($copy['faq'] ?? []),
            'gallery' => (array) ($copy['gallery'] ?? []),
            'badges' => (array) ($copy['badges'] ?? []),
            'icons' => [],
            'features' => [],
            'backdrop_catalog' => [],
            'closing_background' => $copy['closing_background'] ?? null,
            'logo' => $copy['logo'] ?? null,
            'page_content' => self::pageContent(),
            'legal' => self::legal(),
            'gallery_page' => self::galleryPagePhotos(),
        ];
    }

    /**
     * The six experiences, in the live site's order. `slug` is the live page; `name` is the wizard row's name and the key of its page content
     * (`booth:<name>`). Names default to the slug's words until the live headings are captured into the copy file's `booths.<slug>.name`.
     * `preset` is only the wizard's starting description; the owner's own description (copy file) replaces it.
     *
     * @return array<string, array{name: string, preset: string}>
     */
    public static function experiences(): array
    {
        return [
            'branded-photo' => ['name' => 'Branded Photo Experiences', 'preset' => 'open_air'],
            'ai-brand-activations' => ['name' => 'AI & Interactive Brand Activations', 'preset' => 'ai'],
            'robotic-portraits' => ['name' => 'Robotic Portrait Experiences', 'preset' => 'digital'],
            'glam-portraits' => ['name' => 'Glam Portrait Experiences', 'preset' => 'glam'],
            '360-video' => ['name' => '360 Video Experiences', 'preset' => 'three_sixty'],
            'self-service' => ['name' => 'Self-Service Photo Experiences', 'preset' => 'digital'],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function booths(array $captured): array
    {
        $rows = [];
        foreach (self::experiences() as $slug => $e) {
            $c = (array) ($captured[$slug] ?? []);
            $rows[] = [
                'key' => 'mm-' . $slug,
                'name' => (string) ($c['name'] ?? $e['name']),
                'description' => (string) ($c['description'] ?? ''),
                'preset' => $e['preset'],
                'cover' => (string) ($c['cover'] ?? ''),
                'extras' => (array) ($c['extras'] ?? []),
            ];
        }

        return $rows;
    }

    /** @return array<int, array<string, string>> */
    private static function events(array $captured): array
    {
        $out = [];
        foreach (['brand-activations' => ['Brand Activations', 'brand_activations'], 'weddings' => ['Weddings & Social', 'weddings']] as $slug => [$name, $preset]) {
            $c = (array) ($captured[$slug] ?? []);
            $out[] = ['name' => (string) ($c['name'] ?? $name), 'description' => (string) ($c['description'] ?? ''), 'preset' => $preset];
        }

        return $out;
    }

    /** @return array<string, mixed> the customer's captured words and photo file names (modern-moments-copy.json), empty until captured */
    private static function copyFile(): array
    {
        static $data = null;
        $path = __DIR__ . '/modern-moments-copy.json';

        return $data ??= is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : [];
    }

    /** @return array<string, mixed> */
    private static function pagesFile(): array
    {
        static $data = null;
        $path = __DIR__ . '/modern-moments-pages.json';

        return $data ??= is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : [];
    }

    /** @return array<string, array<string, mixed>> per-page content keyed `booth:<name>`, `event:<name>`, `area:<city>` (PageContent fields; photos are file names) */
    public static function pageContent(): array
    {
        return (array) (self::pagesFile()['pages'] ?? []);
    }

    /** @return array<string, array{title: string, body: string}> */
    public static function legal(): array
    {
        return (array) (self::pagesFile()['legal'] ?? []);
    }

    /** @return array<int, string> the portfolio photos, in the live order */
    public static function galleryPagePhotos(): array
    {
        return array_values((array) (self::pagesFile()['gallery_page'] ?? []));
    }

    /** @return array<string, string> tile shape (wide or square) by file */
    public static function galleryPageShapes(): array
    {
        return (array) (self::pagesFile()['gallery_page_shapes'] ?? []);
    }

    /** @param array<string, array<string, mixed>> $pages @return array<int, string> */
    public static function pagePhotoFiles(array $pages): array
    {
        return KalebReferenceInputs::pagePhotoFiles($pages);
    }

    /**
     * What is still empty and must come from the live site before this can be seeded. Empty list = complete.
     *
     * @return array<int, string>
     */
    public static function missingCopy(): array
    {
        $in = self::all();
        $missing = [];
        foreach (['hero_headline', 'hero_subtitle', 'intro_heading', 'services_heading', 'services_intro', 'availability_heading', 'closing_heading', 'faq_heading'] as $key) {
            if (trim((string) ($in['copy'][$key] ?? '')) === '') {
                $missing[] = "copy.{$key}";
            }
        }
        if (trim($in['about']) === '') {
            $missing[] = 'about';
        }
        if ($in['faq'] === []) {
            $missing[] = 'faq (from /faq and /investment)';
        }
        foreach ($in['booths'] as $b) {
            foreach (['description', 'cover'] as $part) {
                if ($b[$part] === '') {
                    $missing[] = "booth '{$b['name']}' {$part}";
                }
            }
        }
        foreach ($in['events'] as $e) {
            if ($e['description'] === '') {
                $missing[] = "event '{$e['name']}' description";
            }
        }
        if ($in['gallery'] === []) {
            $missing[] = 'gallery photos (the hero is the first)';
        }
        if ($in['legal'] === []) {
            $missing[] = 'legal documents (/privacy, /terms) in modern-moments-pages.json';
        }

        return $missing;
    }

    /** Strings that belong to this customer only; no page of any other business may contain them. */
    public static function tokensOfThisBusiness(): array
    {
        return ['Modern Moments', 'modernmomentsstudios', 'Jazmin', 'Ustinavi'];
    }
}
