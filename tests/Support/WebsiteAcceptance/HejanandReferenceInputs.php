<?php

namespace Tests\Support\WebsiteAcceptance;

/**
 * The wizard inputs for the customer site of business "Hejanand" (owner Vytautas Urbelis; trading on Instagram as @thephotodumpco, "The Photo Dump Co.",
 * Sacramento, CA), poured into the Kaleb template with only the colours changed. Same shape as KalebReferenceInputs; read by
 * `website:seed-kaleb --inputs=Hejanand`.
 *
 * SOURCE: screenshots of the owner's own Instagram account (profile, posts, and the Packages / How to Book / Policies highlights), supplied by the owner.
 * Text is copied or closely restated from those; nothing is invented. NOT on Instagram, so left empty on purpose: phone, email, address, reviews,
 * years in business, awards, other cities, legal documents (the rental agreement text was not supplied), and every photo file name.
 *
 * Mapping (wizard answer ← Instagram):
 *   booth_services (a service page each) ← the three packages: Basic ($250, 4 h), Deluxe ($350, 4 h), Premium ($550, 8 h)
 *   event_types                          ← Weddings and Corporate Events (the owner's focus), Birthdays, Quinceañeras. The platform allows 4 event pages (WebsitePageStrategy::MAX_EVENT_PAGES),
 *                                           so Baby Showers and Bridal Showers are named in the about text and FAQ instead
 *   service_area_cities                  ← Sacramento, CA ("& surrounding areas" is said in the footer line; no other city is named)
 *   testimonials                         ← none (no reviews on the account)
 *   primary_cta = quote_request ("DM us your event date and we'll check availability... send you a custom quote" = the Check Availability form)
 *
 * PHOTOS: cropped from the owner's own posted graphics (booth, backdrops, neon signs); guest-face photos are deliberately NOT used until the owner confirms.
 * The logo is optional in the wizard and was not supplied as a file yet. Until the booth/backdrop photos are in place {@see missingCopy()} lists them and the seed command refuses `--apply`.
 */
final class HejanandReferenceInputs
{
    public const BUSINESS_UID = '6af1d3226a6dc';

    /** Black-cherry and hot pink, read from the account's own artwork (hot pink shimmer backdrop, black/burgundy cards, blush light cards). */
    public const THEME = [
        'brand_color' => '#E0107A',
        'secondary_brand_color' => '#1B0A12',
        'dark_bg_color' => '#1B0A12',
        'footer_bg_color' => '#1B0A12',
        'announce_bg_color' => '#1B0A12',
        'tint_color' => '#FCEEF2',
        'page_bg_color' => '#FCEEF2',
    ];

    /** @return array<string, mixed> */
    public static function all(): array
    {
        $copy = self::copyFile();

        return [
            'business' => ['name' => 'The Photo Dump Co.'] + (array) ($copy['business'] ?? []),
            'location' => ['city' => 'Sacramento', 'region' => 'CA', 'country_code' => 'US'],
            'cities' => ['Sacramento, CA'],
            'theme' => self::THEME,
            'pricing_strategy' => 'custom_quote',
            'primary_cta' => 'quote_request',
            'brand_personality' => 'elegant',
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
            'features' => (array) ($copy['features'] ?? []),
            'backdrop_catalog' => (array) ($copy['backdrop_catalog'] ?? []),
            'closing_background' => $copy['closing_background'] ?? null,
            'logo' => $copy['logo'] ?? null,
            'page_content' => self::pageContent(),
            'legal' => self::legal(),
            'gallery_page' => self::galleryPagePhotos(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function booths(array $captured): array
    {
        $rows = [];
        foreach (['basic', 'deluxe', 'premium'] as $slug) {
            $c = (array) ($captured[$slug] ?? []);
            $rows[] = [
                'key' => 'hj-' . $slug,
                'name' => (string) ($c['name'] ?? ''),
                'description' => (string) ($c['description'] ?? ''),
                'preset' => 'digital',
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
        foreach ($captured as $c) {
            $c = (array) $c;
            $out[] = ['name' => (string) ($c['name'] ?? ''), 'description' => (string) ($c['description'] ?? ''), 'preset' => (string) ($c['preset'] ?? 'private_parties')];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function copyFile(): array
    {
        static $data = null;
        $path = __DIR__ . '/hejanand-copy.json';

        return $data ??= is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : [];
    }

    /** @return array<string, mixed> */
    private static function pagesFile(): array
    {
        static $data = null;
        $path = __DIR__ . '/hejanand-pages.json';

        return $data ??= is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : [];
    }

    /** @return array<string, array<string, mixed>> */
    public static function pageContent(): array
    {
        return (array) (self::pagesFile()['pages'] ?? []);
    }

    /** @return array<string, array{title: string, body: string}> */
    public static function legal(): array
    {
        return (array) (self::pagesFile()['legal'] ?? []);
    }

    /** @return array<int, string> */
    public static function galleryPagePhotos(): array
    {
        return array_values((array) (self::pagesFile()['gallery_page'] ?? []));
    }

    /** @return array<string, string> */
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
     * What is still empty and must be supplied before this can be seeded. Empty list = complete.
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
            $missing[] = 'faq';
        }
        if ($in['booths'] === [] || in_array('', array_column($in['booths'], 'name'), true)) {
            $missing[] = 'booth packages (names)';
        }
        foreach ($in['booths'] as $b) {
            foreach (['description', 'cover'] as $part) {
                if ($b[$part] === '') {
                    $missing[] = "booth '{$b['name']}' {$part}";
                }
            }
        }
        if ($in['events'] === []) {
            $missing[] = 'event types';
        }
        foreach ($in['events'] as $e) {
            if ($e['description'] === '') {
                $missing[] = "event '{$e['name']}' description";
            }
        }
        if ($in['gallery'] === []) {
            $missing[] = 'gallery photos (the hero is the first)';
        }
        foreach (self::THEME as $key => $hex) {
            if (\App\Library\Website\Design\BrandColors::normalize($hex) === null) {
                $missing[] = "theme.{$key}";
            }
        }

        return $missing;
    }

    /** Strings that belong to this customer only; no page of any other business may contain them. */
    public static function tokensOfThisBusiness(): array
    {
        return ['Photo Dump', 'thephotodumpco', 'Hejanand'];
    }
}
