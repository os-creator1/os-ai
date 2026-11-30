<?php

namespace Tests\Unit\Website;

use App\Library\Website\Design\WebsiteDesigns;
use App\Models\WebsiteTemplate;
use Database\Seeders\WebsiteTemplateSeeder;
use Tests\TestCase;

/**
 * Three additive, deterministic Photo Booth reference families. They are
 * never added to all() or substituted for the published legacy designs.
 */
final class ThreeReferenceTemplatesTest extends TestCase
{
    private const EXPECTED = [
        'photo_booth_reference_kaleb' => ['reference-kaleb', 'modern'],
        'photo_booth_reference_booths' => ['reference-booths', 'modern'],
        'photo_booth_reference_greenbelt' => ['reference-greenbelt', 'conversion'],
    ];

    public function test_reference_variants_are_seeded_with_bounded_themes_and_existing_designs_are_unchanged(): void
    {
        $this->assertCount(4, WebsiteDesigns::all());
        $templates = array_column(WebsiteTemplateSeeder::templates(), null, 'key');

        foreach (self::EXPECTED as $templateKey => [$variant, $base]) {
            $this->assertArrayHasKey($templateKey, $templates);
            $this->assertTrue($templates[$templateKey]['is_active']);
            $this->assertSame('photo_booth_service', $templates[$templateKey]['niche_key']);
            $this->assertSame($variant, $templates[$templateKey]['theme']['header_variant']);
            $this->assertSame($variant, $templates[$templateKey]['theme']['footer_variant']);
            $this->assertContains($variant, WebsiteTemplate::ALLOWED_THEME_VALUES['header_variant']);

            $design = WebsiteDesigns::forTemplateKey($templateKey);
            $this->assertSame($variant, $design->key);
            $this->assertSame($base, $design->variant('visual_base'));
            $this->assertSame('authored', $design->variant('home_sequence'));
            $this->assertSame($templateKey, WebsiteDesigns::resolve('photo_booth_modern', ['header_variant' => $variant])->templateKey);
            $this->assertArrayNotHasKey($templateKey, WebsiteDesigns::all());
        }

        $this->assertSame('photo_booth_editorial', WebsiteDesigns::resolve('photo_booth_editorial', ['header_variant' => 'editorial'])->templateKey);
        $this->assertSame('photo_booth_emerald', WebsiteDesigns::resolve('photo_booth_emerald', ['header_variant' => 'emerald'])->templateKey);
    }

    public function test_kaleb_light_testimonial_band_defines_dark_foreground_and_muted_text(): void
    {
        $css = file_get_contents(public_path('css/website-design.css'));
        $this->assertNotFalse($css);
        $this->assertSame(1, preg_match('/\\.wd-reference-kaleb \\.wd-band-testimonials\\s*\\{([^}]+)\\}/s', $css, $matches));
        $this->assertStringContainsString('--wd-t-bg: #ffffff;', $matches[1]);
        $this->assertStringContainsString('--wd-t-ink: #000000;', $matches[1]);
        $this->assertStringContainsString('--wd-t-muted: #333333;', $matches[1]);
        $this->assertStringContainsString('--wd-a: #846200;', $matches[1]);
    }

    public function test_reference_home_preserves_interleaved_blocks_and_pins_trust_strip_below_hero(): void
    {
        $sections = [
            ['type' => 'hero'],
            ['type' => 'image_text'],
            ['type' => 'services', 'data' => ['role' => 'events']],
            ['type' => 'text'],
            ['type' => 'testimonials'],
            ['type' => 'services', 'data' => ['role' => 'packages']],
            ['type' => 'faq'],
            ['type' => 'cta'],
        ];

        foreach (array_keys(self::EXPECTED) as $key) {
            $design = WebsiteDesigns::forTemplateKey($key);
            $this->assertSame($sections, $design->orderHomeSections($sections), $key);

            $withStrip = $sections;
            $withStrip[] = ['type' => 'trust_strip'];
            $ordered = $design->orderHomeSections($withStrip);

            $this->assertSame(['hero', 'trust_strip', 'image_text', 'services', 'text', 'testimonials', 'services', 'faq', 'cta'], array_column($ordered, 'type'));
        }
    }

    public function test_questionnaire_collects_independent_hero_and_section_heading_answers_all_optional(): void
    {
        $steps = collect(\Database\Seeders\PhotoboothWebsiteSetupQuestionnaireV3Seeder::steps())->keyBy('key');
        $keys = ['hero_headline', 'hero_subtitle', 'hero_focus', 'intro_heading', 'services_heading', 'features_heading', 'events_heading',
            'packages_heading', 'gallery_heading', 'reviews_heading', 'areas_heading', 'faq_heading', 'closing_heading',
            'announcement_text', 'hero_eyebrow', 'founder_name', 'google_rating', 'google_review_count'];

        foreach ($keys as $key) {
            $this->assertTrue($steps->has($key), "Missing questionnaire step {$key}");
            $this->assertFalse($steps[$key]['required'], "{$key} must stay optional so older flows and blank answers keep deterministic defaults");
            $this->assertSame('answers', $steps[$key]['target_module']);
        }

        $this->assertSame(['center', 'top', 'bottom', 'left', 'right'], array_keys($steps['hero_focus']['options']));
        foreach ($keys as $key) {
            $this->assertArrayNotHasKey('screen', $steps[$key], 'one question per page outside the basics');
        }
    }

    public function test_reference_css_uses_the_measured_reference_values(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        $this->assertStringContainsString('--wd-btn-radius: 75px;', $css);          // Kaleb pill buttons
        $this->assertStringContainsString('--wd-announce-bg: #fac815;', $css);      // Kaleb yellow announcement bar
        $this->assertStringContainsString('linear-gradient(90deg, #188bf6, #00c9ff)', $css); // Booths gradient buttons
        $this->assertStringContainsString('--wd-head-weight: 900;', $css);          // Greenbelt heavy uppercase headings
        $this->assertStringContainsString('--wd-btn-radius: 9999px;', $css);        // Greenbelt peach pills
    }

    public function test_inquiry_label_normalisation_applies_only_to_reference_designs(): void
    {
        $resolver = app(\App\Library\Website\Design\WebsiteCtaResolver::class);
        $authored = ['label' => 'Check Availability', 'url' => '/photo-booth-contact'];
        $siteCta = ['kind' => 'contact_page', 'label' => 'Contact us', 'url' => '/contact-here'];
        $pageUrls = ['photo-booth-contact' => '/contact-here'];

        // A canonical template keeps the button its owner/generator wrote, whatever the site CTA is.
        $this->assertSame(['label' => 'Check Availability', 'url' => '/contact-here'], $resolver->sectionCta($authored, $siteCta, $pageUrls));
        // A reference design never advertises Check Availability unless the resolved site CTA itself is the live-form CTA.
        $this->assertSame(['label' => 'Contact us', 'url' => '/contact-here'], $resolver->sectionCta($authored, $siteCta, $pageUrls, true));
        $live = ['kind' => 'form', 'label' => 'Check Availability', 'url' => '/contact-here'];
        $this->assertSame(['label' => 'Check Availability', 'url' => '/contact-here'], $resolver->sectionCta($authored, $live, $pageUrls, true));
    }

    public function test_greenbelt_featured_package_card_is_never_white_text_on_white(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        $this->assertSame(1, preg_match('/\.wd-reference-greenbelt \.wd-ref-packages \.wd-card-featured\s*\{([^}]+)\}/', $css, $card));
        $this->assertStringContainsString('background: #2a1d45;', $card[1]);
        $this->assertStringContainsString('color: #ffffff;', $card[1]);
        $this->assertSame(1, preg_match('/\.wd-reference-greenbelt \.wd-ref-packages \.wd-card-featured p[^{]*\{([^}]+)\}/', $css, $text));
        $this->assertStringContainsString('color: #ffffff;', $text[1], 'description and price must stay light on the dark featured card');
    }

    public function test_greenbelt_founder_panel_uses_dark_text_on_the_peach_background(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        $this->assertStringContainsString('.wd-reference-greenbelt .wd-band.wd-ref-founder .wd-section-title', $css);
        $this->assertSame(1, preg_match('/\.wd-reference-greenbelt \.wd-band\.wd-ref-founder \.wd-section-title[^{]*\{([^}]+)\}/', $css, $m));
        $this->assertStringContainsString('color: #2a1d45;', $m[1], 'founder heading and story are dark plum on peach (white on #f4a28f is ~2:1)');
        $this->assertStringNotContainsString('wd-ref-founder { background: #f4a28f; color: #fff; }', $css);
    }

    public function test_greenbelt_promo_strip_heading_stays_dark_plum_on_peach_and_outranks_the_cta_band_rule(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        // `.wd-band-cta h2 { color: #fff }` (2 classes) comes later and would win over a 2-class strip rule: the strip rule needs 3.
        $this->assertSame(1, preg_match('/\.wd-reference-greenbelt \.wd-band-cta\.wd-ref-strip h2\s*\{([^}]+)\}/', $css, $m));
        $this->assertStringContainsString('color: #2a1d45;', $m[1], 'white on peach #f4a28f is ~2:1');
        $this->assertSame(1, preg_match('/\.wd-reference-greenbelt \.wd-cta-has-photo h2\s*\{([^}]+)\}/', $css, $tile));
        $this->assertStringContainsString('color: #2a1d45;', $tile[1], 'the photo-tile layout heading is dark too');
    }

    public function test_addon_bands_show_a_readable_price_and_no_per_item_button(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        $this->assertStringContainsString('.wd-reference-booths .wd-band.wd-ref-addons .wd-card .wd-btn', $css);
        $this->assertSame(1, preg_match('/\.wd-reference-booths \.wd-band\.wd-ref-addons \.website-service-price[^{]*\{([^}]+)\}/', $css, $m));
        $this->assertStringContainsString('color: #ffffff;', $m[1], 'the add-on price must be light on the navy Booths band');
    }

    public function test_tablet_keeps_the_reference_structure_and_phones_reset_the_desktop_card_placement(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        // Tablet (700-959px): the split hero stays side by side for Kaleb and Greenbelt, as on the references.
        $this->assertMatchesRegularExpression('/@media \(min-width: 700px\) and \(max-width: 959px\)\s*\{[^@]*wd-reference-kaleb \.wd-hero-is-split \.wd-hero-grid/s', $css);
        // Phones and tablets: the booth card is ONE column by default (photos above the text); the two-column placement (it needs 1254px) exists only from 1260px.
        $this->assertMatchesRegularExpression('/\.wd-reference-kaleb \.wd-ref-booths \.wd-card \{ display: grid; grid-template-columns: minmax\(0, 1fr\);/', $css);
        $this->assertMatchesRegularExpression('/@media \(min-width: 1260px\)\s*\{[^@]*\.wd-reference-kaleb \.wd-ref-booths \.wd-card \{ display: grid; grid-template-columns: 375px 525px;/s', $css);
        // The inline header only starts where it fits (the nav lists measure 624-675px).
        $this->assertStringContainsString('@media (min-width: 920px) and (max-width: 959px)', $css);
    }

    public function test_script_words_are_set_only_where_the_owner_marked_them_and_headings_are_escaped(): void
    {
        $kaleb = \App\Library\Website\Design\WebsiteDesigns::forTemplateKey('photo_booth_reference_kaleb');
        $booths = \App\Library\Website\Design\WebsiteDesigns::forTemplateKey('photo_booth_reference_booths');

        $this->assertSame('Our Photo Booth <span class="wd-accent-word">Experience</span>', (string) $kaleb->sectionHeading('Our Photo Booth *Experience*'));
        $this->assertSame('We make every event extraordinary!', (string) $kaleb->sectionHeading('We make every event extraordinary!'), 'no marker, no script: the last word is never restyled automatically');
        $this->assertSame('<span class="wd-accent-word">Reviews</span>', (string) $kaleb->sectionHeading('*Reviews*'));
        $this->assertSame('A <span class="wd-accent-word">B</span> and <span class="wd-accent-word">C</span>!', (string) $kaleb->sectionHeading('A *B* and *C*!'));
        $this->assertSame('&lt;b&gt;x&lt;/b&gt; <span class="wd-accent-word">&lt;i&gt;y&lt;/i&gt;</span>', (string) $kaleb->sectionHeading('<b>x</b> *<i>y</i>*'), 'every part is escaped');
        $this->assertSame('Our Photo Booth Experience', (string) $booths->sectionHeading('Our Photo Booth *Experience*'), 'other designs show the words plain, without asterisks');
        $this->assertSame('Areas we serve', \App\Library\Website\Design\WebsiteDesign::stripAccentMarkers('Areas we *serve*'));
    }

    public function test_the_section_icon_is_constrained_at_every_width_and_the_page_editor_keeps_unedited_section_data(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        // Outside any media query: phones and tablets never get a full-width icon.
        $this->assertMatchesRegularExpression('/^\.wd-cta-icon img \{ display: block; width: 120px; max-width: 100%;/m', $css);

        // Saving a page in the editor starts from the stored section/item data, so fields the editor does not show (script-word markers,
        // photos, labels, design options) are never silently dropped.
        $editor = (string) file_get_contents(resource_path('views/customer/business/website/page-form.blade.php'));
        $this->assertStringContainsString("var data = JSON.parse(JSON.stringify(block._orig || {}));", $editor);
        $this->assertStringContainsString("var item = JSON.parse(JSON.stringify(row._orig || {}));", $editor);
        $this->assertStringContainsString('wrap._orig = data;', $editor);
        $this->assertStringContainsString('row._orig = item;', $editor);
    }

    public function test_fixed_header_geometry_starts_where_it_fits_and_the_contact_band_is_hidden_on_home_only(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        // The button's right edge is at x1351: that geometry may not apply below 1360px.
        $this->assertMatchesRegularExpression('/@media \(min-width: 1360px\)\s*\{\s*\.wd-reference-kaleb \.wd-header-inner \{ gap: 0; \}[^@]*\.wd-nav-cta \{ position: absolute; left: 566px;/s', $css);
        $this->assertStringContainsString('.wd-reference-kaleb main:has(.wd-hero:not(.wd-hero-inner-page)) .wd-band-contact_details { display: none; }', $css);
        $this->assertStringNotContainsString('.wd-reference-kaleb .wd-band-contact_details { display: none; }', $css);
    }

    public function test_fixed_feature_rows_start_where_they_fit_and_the_full_faq_link_stays_visible(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        // 175 + 2*530 + 30 = 1265px, and the button row 145 + 570 + 10 + 570 = 1295px: neither may apply below 1300px.
        $this->assertMatchesRegularExpression('/@media \(min-width: 1300px\)\s*\{\s*\/\* feature rows[^@]*figure:has\(\.wd-btn\) \{ grid-template-columns: 570px 570px;/s', $css);
        $this->assertStringNotContainsString('.website-faq-more { display: none; }', $css, 'visitors keep the route to the complete FAQ');
        // The button row grows with its content and its photo box is fixed (any aspect ratio is cropped to it), so it can never cover the next section.
        $this->assertStringContainsString('padding: 0 145px; min-height: 389px;', $css);
        $this->assertStringContainsString('figure:has(.wd-btn) img { width: 570px; height: 380px; object-fit: cover;', $css);
    }

    public function test_the_review_layout_grows_and_wraps_with_the_number_of_reviews(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));
        $this->assertStringContainsString('.website-testimonials-row { display: flex; align-items: center; width: 1140px; min-height: 317px;', $css);
        $this->assertStringContainsString('.website-testimonials-grid { display: flex; flex: 1 1 0; min-width: 0; flex-wrap: wrap;', $css);
        $this->assertStringNotContainsString('width: 1140px; height: 317px;', $css, 'a fixed height would let long or many reviews overlap the next section');
    }

    public function test_the_reference_fonts_are_self_hosted_with_the_exact_faces_the_reference_loads(): void
    {
        $css = (string) file_get_contents(public_path('css/website-reference-fonts.css'));
        foreach ([
            "font-family: 'Sen'; font-style: normal; font-weight: 400 800" => 'Sen-variable.woff2',
            "font-family: 'Corinthia'; font-style: normal; font-weight: 700" => 'Corinthia-700.woff2',
            "font-family: 'Lato'; font-style: normal; font-weight: 300" => 'Lato-300.woff2',
            "font-family: 'Lato'; font-style: normal; font-weight: 900" => 'Lato-900.woff2',
        ] as $face => $file) {
            $this->assertStringContainsString($face, $css);
            $this->assertStringContainsString('/fonts/website-reference/' . $file, $css);
            $this->assertFileExists(public_path('fonts/website-reference/' . $file));
        }
        $this->assertStringNotContainsString('https://fonts.', $css, 'no runtime dependency on a font CDN');
    }

    public function test_signature_components_have_their_reduced_motion_fallback_and_no_overflow_guards(): void
    {
        $css = (string) file_get_contents(public_path('css/website-design.css'));

        // Ticker: motion is transform-only and stops (static, wrapped, loop copy hidden) for prefers-reduced-motion.
        $this->assertStringContainsString('@keyframes wd-marquee-scroll', $css);
        $this->assertStringContainsString('animation: wd-marquee-scroll', $css);
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\)\s*\{[^@]*\.wd-marquee-track \{ animation: none;[^}]*\}[^@]*\.wd-marquee-copy \{ display: none; \}/s', $css);
        $this->assertStringContainsString('.wd-marquee { overflow: hidden;', $css);

        // Awards strip: badges are shown whole (contain), never cropped, and wrap instead of overflowing.
        $this->assertMatchesRegularExpression('/\.wd-ref-badges \.website-gallery-item img \{[^}]*object-fit: contain;/', $css);
        $this->assertMatchesRegularExpression('/\.wd-ref-badges \.website-gallery-grid \{[^}]*flex-wrap: wrap;/', $css);

        // Collage: grid placement inside its own box (cannot overlap the text or overflow).
        $this->assertMatchesRegularExpression('/website-image-text-media\.wd-collage \{[^}]*display: grid;[^}]*aspect-ratio: 11 \/ 9;/', $css);

        // Promo strip: stacks on phones.
        $this->assertMatchesRegularExpression('/@media \(max-width: 699px\)\s*\{[^@]*wd-cta-has-photo \{ grid-template-columns: minmax\(0, 1fr\); \}/s', $css);
    }
}
