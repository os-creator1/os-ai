<?php

namespace Tests\Feature\Website\Acceptance;

use App\Library\Website\WebsiteAiGenerationClient;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Website\Concerns\CreatesWebsiteFixtures;
use Tests\Feature\Website\Concerns\DrivesGuidedWizard;
use Tests\Support\WebsiteAcceptance\PhotoBoothFixture;
use Tests\TestCase;

/**
 * The signature components of the three reference designs, through the real guided questionnaire and the deterministic blueprint (no AI
 * call): Kaleb's awards strip and photo-led booth rows, Booths' two-photo intro collage, Greenbelt's event ticker and photo-tile strip.
 * Owner-supplied media only; every component must degrade to nothing (or a single image) when the media is missing, never repeat a photo to
 * fill a composition, and never leak into the canonical templates. Fixture business and fixture images: NOT client acceptance.
 */
final class ReferenceSignatureComponentsTest extends TestCase
{
    use RefreshDatabase;
    use CreatesWebsiteFixtures;
    use DrivesGuidedWizard;

    private string $publicRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedGuidedWizard();

        $this->publicRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ref-signature-' . uniqid();
        mkdir($this->publicRoot, 0755, true);
        $this->app->usePublicPath($this->publicRoot);

        $ai = \Mockery::mock(WebsiteAiGenerationClient::class);
        $ai->shouldNotReceive('complete');
        $ai->shouldReceive('lastCallWasBudgetExhausted')->andReturn(false);
        $ai->shouldReceive('lastRefusalReason')->andReturn(null);
        $this->app->instance(WebsiteAiGenerationClient::class, $ai);
    }

    protected function tearDown(): void
    {
        if ($this->publicRoot !== '' && is_dir($this->publicRoot)) {
            exec('rm -rf ' . escapeshellarg($this->publicRoot));
        }
        parent::tearDown();
    }

    protected function uploadPhoto(string $name = 'photo', string $unique = ''): string
    {
        $response = $this->jpost($this->url('backdrop-image.upload'), ['photo' => PhotoBoothFixture::jpeg(900, 700, $name, crc32($name . $unique) % 1000), 'name' => $name]);
        $response->assertOk();

        return (string) $response->json('path');
    }

    /** @return array<int, string> asset uids; the first is the homepage cover */
    private function uploadGallery(int $count, ?string $categoryTag = null, bool $cover = true): array
    {
        $uids = [];
        for ($i = 0; $i < $count; $i++) {
            $payload = ['photos' => [PhotoBoothFixture::jpeg($categoryTag === 'award_badge' ? 400 : 1600, $categoryTag === 'award_badge' ? 400 : 1067, ($categoryTag ?? 'event') . '-' . $i, 300 + $i + ($categoryTag === null ? 0 : 50))]];
            if ($categoryTag !== null) {
                $payload['category_tag'] = $categoryTag;
            }
            $response = $this->withHeaders(['Accept' => 'application/json'])->post($this->url('gallery.upload'), $payload);
            $response->assertOk();
            $uids[] = (string) $response->json('assets.0.uid');
        }
        if ($cover && $uids !== []) {
            $this->jpost(route('customer.workspaces.businesses.website.setup.gallery.update', [$this->workspace->uid, $this->business->uid, $uids[0]]), ['is_cover' => '1'])->assertOk();
        }

        return $uids;
    }

    /** @return array{0: Website, 1: array<int, array<string, mixed>>} */
    private function generate(string $templateKey, int $photos = 6, int $badges = 0, array $setup = [], ?string $announcement = null, array $copy = [], int $icons = 0): array
    {
        $this->tenant(['name' => 'Signature Fixture'], ['city' => 'Boise', 'region' => 'ID']);
        // Event types carry the owner's own event photographs (as in the guided-path fixture), so the event cards are realistic.
        $setup += ['event_types' => fn () => $this->continueStep('event_types', ['items' => [
            ['key' => 'e-w', 'name' => 'Weddings', 'description' => 'Wedding fun.', 'preset' => 'weddings', 'visible' => '1', 'image_path' => $this->uploadPhoto('wedding-event')],
            ['key' => 'e-c', 'name' => 'Corporate Events', 'description' => 'Company parties.', 'preset' => 'corporate', 'visible' => '1', 'image_path' => $this->uploadPhoto('corporate-event')],
        ]])];
        $this->completeGuidedSetup($setup);
        $gallery = $photos > 0 ? $this->uploadGallery($photos) : [];
        if ($badges > 0) {
            $this->badgeUids = $this->uploadGallery($badges, 'award_badge', false);
        }
        $this->iconUids = $icons > 0 ? $this->uploadGallery($icons, 'section_icon', false) : [];
        $this->galleryUids = $gallery;
        if ($announcement !== null) {
            $this->continueStep('announcement_text', ['value' => $announcement])->assertOk();
        }
        foreach ($copy as $step => $value) {
            $this->continueStep($step, ['value' => $value])->assertOk();
        }
        Website::where('business_id', $this->business->id)->update(['template_key' => $templateKey]);
        $this->post($this->url('generate'), ['answers_revision' => $this->wizardSession()->answers_revision])->assertRedirect();
        $website = Website::where('business_id', $this->business->id)->firstOrFail();

        return [$website, $website->pages()->where('is_home', true)->firstOrFail()->sections];
    }

    /** @var array<int, string> */
    private array $badgeUids = [];

    /** @var array<int, string> */
    private array $galleryUids = [];

    /** @var array<int, string> */
    private array $iconUids = [];

    private function homeHtml(Website $website): string
    {
        $page = $website->pages()->where('is_home', true)->firstOrFail();

        return $this->get(route('customer.workspaces.businesses.website.preview', [$this->workspace->uid, $this->business->uid, $page->uid]))->assertOk()->getContent();
    }

    /** Set DUMP_OUT=/dir to write every page's rendered preview HTML and its images (used for the screenshot comparison). */
    private function dumpIfRequested(string $templateKey, Website $website): void
    {
        $out = getenv('DUMP_OUT');
        if (! is_string($out) || $out === '') {
            return;
        }

        $dir = $out . '/' . $templateKey;
        @mkdir($dir, 0755, true);
        foreach ($website->pages()->get() as $page) {
            $response = $this->get(route('customer.workspaces.businesses.website.preview', [$this->workspace->uid, $this->business->uid, $page->uid]));
            file_put_contents($dir . '/' . ($page->is_home ? 'home' : preg_replace('/[^a-z0-9]+/i', '-', (string) $page->slug)) . '.html', $response->getContent());
        }
        exec('cp -r ' . escapeshellarg($this->publicRoot) . '/images ' . escapeshellarg($dir) . '/images 2>&1');
    }

    private function section(array $sections, string $ref): ?array
    {
        return collect($sections)->first(fn ($s) => ($s['data']['ref'] ?? null) === $ref);
    }

    // ------------------------------------------------------------------ Kaleb

    public function test_kaleb_awards_strip_shows_only_the_owners_badge_images_and_keeps_them_out_of_the_gallery_and_hero(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_kaleb', 6, 3);

        $strip = $this->section($sections, 'badges');
        $this->assertNotNull($strip, 'the awards strip is missing');
        $this->assertSame('gallery', $strip['type']);
        $this->assertEqualsCanonicalizing($this->badgeUids, collect($strip['data']['items'])->pluck('image')->all());
        $this->assertSame('hero', $sections[0]['type']);
        $this->assertSame('badges', $sections[1]['data']['ref'], 'the strip sits directly under the hero');

        // Badge images are never the hero, never in the photo gallery, and the text facts strip is not stamped on top of them.
        $this->assertNotContains($sections[0]['data']['background_image'] ?? null, $this->badgeUids);
        $galleryItems = collect($sections)->where('type', 'gallery')->reject(fn ($s) => ($s['data']['ref'] ?? null) === 'badges')->flatMap(fn ($s) => collect($s['data']['items'])->pluck('image'))->all();
        $this->assertSame([], array_values(array_intersect($galleryItems, $this->badgeUids)));
        $this->assertNull(collect($sections)->firstWhere('type', 'trust_strip'));

        $html = $this->homeHtml($website);
        $this->assertStringContainsString('wd-ref-badges', $html);
    }

    public function test_award_badges_never_become_the_hero_image_fallback_when_there_are_no_photos(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_kaleb', 0, 3);
        $this->assertNotNull($this->section($sections, 'badges'));

        $html = $this->homeHtml($website);
        $main = (int) strpos($html, 'id="wd-main"');
        $beforeStrip = substr($html, $main, (int) strpos($html, 'wd-ref-badges', $main) - $main);
        // Nothing above the awards strip (the hero) may be a Website gallery asset: a badge logo is not photography (the hero may still use the business's own photo).
        $this->assertStringNotContainsString('/images/websites/', $beforeStrip);
        $this->assertStringContainsString('/images/websites/', substr($html, (int) strpos($html, 'wd-ref-badges')), 'the badges themselves still render');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('referenceTemplates')]
    public function test_homepage_event_cards_show_the_owners_event_photos_and_only_those(string $templateKey): void
    {
        [$website, $sections] = $this->generate($templateKey, 6, 2);

        $events = collect($sections)->firstWhere('data.ref', 'events');
        $this->assertNotNull($events, 'the events band is missing');
        $images = collect($events['data']['items'])->pluck('image')->all();
        $this->assertCount(2, $images);
        $this->assertNotContains(null, $images, 'every event card carries its own photo');
        $this->assertCount(2, array_unique($images));
        // Never a gallery photo or an award badge standing in for an event photo.
        $this->assertSame([], array_values(array_intersect($images, [...$this->galleryUids, ...$this->badgeUids])));

        // Rendered: both event photographs are real <img> tags inside the events band.
        $html = $this->homeHtml($website);
        $start = (int) strpos($html, 'wd-ref-events');
        $this->assertGreaterThan(0, $start, 'the events band renders');
        $band = substr($html, $start, 6000);
        $this->assertGreaterThanOrEqual(2, substr_count($band, '<img'));
    }

    /** @return array<string, array{0: string}> */
    public static function referenceTemplates(): array
    {
        return ['booths' => ['photo_booth_reference_booths'], 'greenbelt' => ['photo_booth_reference_greenbelt']];
    }

    public function test_kaleb_booths_section_carries_the_owners_eyebrow_intro_label_and_marked_script_word_and_no_second_areas_list(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_kaleb', 6, 0, [], null, [
            'services_heading' => 'Our Photo Booth *Experience*',
            'services_eyebrow' => 'EXPLORE OUR PACKAGE',
            'services_intro' => 'An owner written introduction to the booths.',
            'booth_label' => 'PACKAGE',
        ]);

        $booths = $this->section($sections, 'booths');
        $this->assertSame('Our Photo Booth *Experience*', $booths['data']['heading']);
        $this->assertSame('EXPLORE OUR PACKAGE', $booths['data']['eyebrow']);
        $this->assertSame('An owner written introduction to the booths.', $booths['data']['intro']);
        $this->assertSame('PACKAGE', $booths['data']['item_label']);

        $html = $this->homeHtml($website);
        $this->assertStringContainsString('<p class="wd-section-eyebrow">EXPLORE OUR PACKAGE</p>', $html);
        $this->assertStringContainsString('Our Photo Booth <span class="wd-accent-word">Experience</span>', $html, 'only the marked word is set in the script face');
        $this->assertStringContainsString('<p class="wd-item-label">PACKAGE</p>', $html);
        $this->assertStringNotContainsString('*Experience*', $html, 'markers never print');

        // The default "Areas we *serve*" list is still recognised as the areas list: no second, generated one is added.
        $this->assertSame(1, substr_count(strtolower(strip_tags($html)), 'areas we serve'));
    }

    public function test_the_script_word_markers_and_new_wording_are_kaleb_only_and_never_print_in_other_designs(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_booths', 6, 0, [], null, [
            'services_heading' => 'Our Booths *Line-up*', 'services_eyebrow' => 'SHOULD NOT APPEAR', 'booth_label' => 'NOR THIS',
        ]);

        $booths = $this->section($sections, 'booths');
        $this->assertArrayNotHasKey('eyebrow', $booths['data'], 'the eyebrow/label wording belongs to the Luxury Photo Booth design only');
        $this->assertArrayNotHasKey('item_label', $booths['data']);
        $html = $this->homeHtml($website);
        $this->assertStringContainsString('Our Booths Line-up', $html, 'another design shows the heading plain');
        $this->assertStringNotContainsString('*Line-up*', $html);
        $this->assertStringNotContainsString('SHOULD NOT APPEAR', $html);
    }

    public function test_kaleb_intro_shows_the_owners_first_section_icon_above_its_heading_and_icons_never_enter_the_photo_pools(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_kaleb', 6, 0, [], null, ['intro_heading' => 'We Make Every Event *Extraordinary!*'], 2);

        $intro = $this->section($sections, 'intro');
        $this->assertSame('cta', $intro['type']);
        $this->assertSame($this->iconUids[0], $intro['data']['icon'], 'the first uploaded icon is the introduction\'s mark');
        $this->assertSame('We Make Every Event *Extraordinary!*', $intro['data']['heading']);

        // Icons are never a hero, a booth/event photo, a gallery photo or a badge.
        $pooled = collect($sections)->flatMap(fn ($s) => array_merge(
            [$s['data']['background_image'] ?? null, $s['data']['image'] ?? null, $s['data']['image_secondary'] ?? null],
            collect($s['data']['items'] ?? [])->pluck('image')->all(),
        ))->filter()->all();
        $this->assertSame([], array_values(array_intersect($pooled, $this->iconUids)));

        $html = $this->homeHtml($website);
        $this->assertStringContainsString('class="wd-cta-icon"', $html);
        $this->assertStringContainsString('We Make Every Event <span class="wd-accent-word">Extraordinary!</span>', $html);
    }

    public function test_kaleb_without_icons_has_no_icon_and_a_long_story_is_kept_whole_up_to_eight_hundred_characters(): void
    {
        $about = str_repeat('A sentence that is exactly fifty characters long. ', 12);   // 600 characters
        [$website, $sections] = $this->generate('photo_booth_reference_kaleb', 6, 0, ['about_story' => fn () => $this->continueStep('about_story', ['value' => trim($about)])]);

        $intro = $this->section($sections, 'intro');
        $this->assertArrayNotHasKey('icon', $intro['data']);
        $this->assertSame(trim($about), $intro['data']['body'], 'the whole story, not a 300-character cut');
        $this->assertStringNotContainsString('wd-cta-icon', $this->homeHtml($website));
    }

    public function test_the_page_editor_loads_the_stored_section_data_whole_so_a_save_cannot_drop_unedited_fields(): void
    {
        [$website] = $this->generate('photo_booth_reference_kaleb', 6, 0, [], null, ['services_eyebrow' => 'EXPLORE OUR PACKAGE', 'booth_label' => 'PACKAGE', 'services_heading' => 'Our Photo Booth *Experience*']);
        $home = $website->pages()->where('is_home', true)->firstOrFail();

        $this->app->usePublicPath(base_path('public'));   // the editor layout reads the real asset manifest
        $html = $this->get(route('customer.workspaces.businesses.website.pages.edit', [$this->workspace->uid, $this->business->uid, $home->uid]))->assertOk()->getContent();
        // The editor receives the stored data (including fields it has no control for) and starts every save from it.
        $this->assertStringContainsString('EXPLORE OUR PACKAGE', $html);
        $this->assertStringContainsString('item_label', $html);
        $this->assertStringContainsString('wrap._orig = data;', $html);
        $this->assertStringContainsString('JSON.parse(JSON.stringify(block._orig || {}))', $html);
    }

    public function test_kaleb_home_below_the_booths_is_built_from_the_owners_answers_and_is_kaleb_only(): void
    {
        $copy = [
            'availability_heading' => 'Check Availability For Your Event Date!', 'availability_body' => 'Owner availability line.',
            'features_heading' => 'All Of Our Package Include The Following Features',
            'feature_links' => "Floral wall | PREVIEW OUR COLLECTION → | backdrops\nNo such row | IGNORED | gallery\nBad | target | elsewhere",
            'reviews_heading' => '*Reviews*', 'reviews_intro' => 'Owner reviews introduction.',
            'events_heading' => '*Event Types*', 'events_link_marker' => '👆', 'areas_heading' => '*Areas We Serve*', 'area_link_suffix' => 'Photo Booth Rental', 'areas_button' => 'View Past Events',
            'faq_heading' => 'FAQs', 'closing_eyebrow' => 'Spots are filling up fast!', 'closing_heading' => 'Secure My Booth!', 'closing_note' => "Let's party!",
            'footer_taglines' => 'Smile., Socialize., SenD.', 'footer_service_line' => 'Serving the owner region', 'footer_copyright' => '© The owner copyright line.',
        ];
        [$website, $sections] = $this->generate('photo_booth_reference_kaleb', 6, 0, ['testimonials' => fn () => $this->continueStep('testimonials', ['items' => [['quote' => 'Fixture review one.', 'author_name' => 'A. Person', 'author_title' => 'Wedding']]])], null, $copy, 3);
        $this->assertSame(['intro', 'booths', 'availability', 'feature-rows', 'reviews', 'events', 'areas', 'faq', 'closing'], array_values(array_filter(array_map(fn ($sec) => $sec['data']['ref'] ?? null, $sections))), 'the reference order below the hero');

        $availability = $this->section($sections, 'availability');
        $this->assertSame('Check Availability For Your Event Date!', $availability['data']['heading']);
        $this->assertSame($this->iconUids[1], $availability['data']['icon']);
        $this->assertCount(4, $availability['data']['strip_images']);
        $this->assertNotContains($this->galleryUids[0], $availability['data']['strip_images'], 'the hero/cover photo is never repeated in the strip');
        $this->assertSame(array_values(array_unique($availability['data']['strip_images'])), $availability['data']['strip_images'], 'no photo twice');

        $rows = $this->section($sections, 'feature-rows');
        $this->assertSame('backdrops', $rows['data']['items'][0]['link_to'], 'only a row the owner named gets a link');
        $this->assertArrayNotHasKey('link_to', $rows['data']['items'][1] ?? []);
        $this->assertSame('Owner reviews introduction.', $this->section($sections, 'reviews')['data']['intro']);
        $this->assertSame($this->iconUids[2], $this->section($sections, 'reviews')['data']['badge_image']);
        $this->assertTrue($this->section($sections, 'faq')['data']['open_first']);
        $this->assertSame('Spots are filling up fast!', $this->section($sections, 'closing')['data']['eyebrow']);
        $this->assertSame("Let's party!", $this->section($sections, 'closing')['data']['note']);

        $html = $this->homeHtml($website);
        $this->assertStringContainsString('class="wd-cta-strip"', $html);
        $this->assertStringContainsString('PREVIEW OUR COLLECTION →', $html);
        $this->assertStringContainsString('class="wd-link-list"', $html);
        $this->assertSame(1, preg_match_all('/<details class="website-faq-item"\s+open\s*>/', $html), 'only the first answer starts open');
        $this->assertStringContainsString('<span class="wd-btn-note">Let&#039;s party!</span>', $html);
        $this->assertStringContainsString('class="wd-footer-taglines"', $html);
        $this->assertStringContainsString('Serving the owner region', $html);
        $this->assertStringContainsString('© The owner copyright line.', $html);

        // Another design never receives any of this wording or these sections.
        [$other, $otherSections] = $this->generate('photo_booth_reference_booths', 6, 0, [], null, $copy, 3);
        $this->assertNull($this->section($otherSections, 'availability'));
        $otherHtml = $this->homeHtml($other);
        foreach (['Owner availability line.', 'Spots are filling up fast!', 'Serving the owner region', 'wd-footer-taglines', 'wd-cta-strip'] as $needle) {
            $this->assertStringNotContainsString($needle, $otherHtml);
        }
    }

    public function test_the_luxury_menu_lists_the_browsable_pages_with_the_owners_labels_and_other_designs_keep_theirs(): void
    {
        [$website] = $this->generate('photo_booth_reference_kaleb', 6, 0, [], null, ['menu_labels' => "Mirror Photo Booth | Magic Mirror Photo Booth\ngallery | The Event Gallery"]);
        $html = $this->homeHtml($website);
        $nav = substr($html, (int) strpos($html, 'data-wd-nav'), 4000);
        $nav = substr($nav, 0, (int) strpos($nav, '</nav>'));
        $this->assertStringContainsString('The Event Gallery', $nav, 'the owner relabelled the gallery entry');
        $this->assertStringContainsString('Backdrop Collection', $nav, 'plain default for the other fixed destination');
        $this->assertStringContainsString('Magic Mirror Photo Booth', $nav, 'a booth page is matched by its title');
        $this->assertStringNotContainsString('>Home<', $nav);
        $this->assertStringNotContainsString('>Contact<', $nav);
        $gallery = $website->pages()->where('slug', 'gallery')->firstOrFail();
        $galleryHtml = $this->get(route('customer.workspaces.businesses.website.preview', [$this->workspace->uid, $this->business->uid, $gallery->uid]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<a class="wd-logo" href="[^"]+"/', $galleryHtml, 'the logo still links home without a Home entry');

        [$other] = $this->generate('photo_booth_reference_booths', 6, 0, [], null, ['menu_labels' => 'gallery | Should Not Apply']);
        $otherHtml = $this->homeHtml($other);
        $otherNav = substr($otherHtml, (int) strpos($otherHtml, 'data-wd-nav'), 4000);
        $this->assertStringContainsString('>Home<', $otherNav);
        $this->assertStringNotContainsString('Should Not Apply', $otherHtml);
    }

    public function test_kaleb_without_badge_images_has_no_awards_strip_and_invents_nothing(): void
    {
        [, $sections] = $this->generate('photo_booth_reference_kaleb', 6, 0);

        $this->assertNull($this->section($sections, 'badges'));
        $this->assertSame([], collect($sections)->where('type', 'gallery')->filter(fn ($s) => ($s['data']['ref'] ?? null) === 'badges')->all());
    }

    public function test_kaleb_booth_rows_show_the_booths_own_extra_photos_and_never_gallery_photos(): void
    {
        $this->tenant(['name' => 'Signature Fixture'], ['city' => 'Boise', 'region' => 'ID']);
        $this->completeGuidedSetup(['booth_services' => fn () => $this->continueStep('booth_services', ['items' => [
            ['key' => 'k-mirror', 'name' => 'Mirror Photo Booth', 'description' => 'An interactive mirror.', 'preset' => 'mirror', 'visible' => '1',
                'image_path' => $this->uploadPhoto('mirror-cover'), 'extra_image_paths' => [$this->uploadPhoto('mirror-extra-1'), $this->uploadPhoto('mirror-extra-2')]],
            ['key' => 'k-open', 'name' => 'Open-Air Photo Booth', 'description' => 'A modern open booth.', 'preset' => 'open_air', 'visible' => '1', 'image_path' => $this->uploadPhoto('open-cover')],
        ]])]);
        $this->uploadGallery(6);
        $this->badgeUids = $this->uploadGallery(3, 'award_badge', false);
        Website::where('business_id', $this->business->id)->update(['template_key' => 'photo_booth_reference_kaleb']);
        $this->post($this->url('generate'), ['answers_revision' => $this->wizardSession()->answers_revision])->assertRedirect();
        $website = Website::where('business_id', $this->business->id)->firstOrFail();
        $sections = $website->pages()->where('is_home', true)->firstOrFail()->sections;

        $booths = $this->section($sections, 'booths');
        $this->assertTrue($booths['data']['editorial']);
        $mirror = collect($booths['data']['items'])->firstWhere('name', 'Mirror Photo Booth');
        $open = collect($booths['data']['items'])->firstWhere('name', 'Open-Air Photo Booth');
        $this->assertCount(1, $mirror['extra_images'], 'one of the booth\'s own extra photos beside its main photo (the reference pairs two)');
        $this->assertNotContains($mirror['image'], $mirror['extra_images']);
        $this->assertArrayNotHasKey('extra_images', $open, 'a booth with no extra photos gets none (never a gallery photo)');
        $this->assertSame([], array_values(array_intersect($mirror['extra_images'], $this->galleryUids)));

        $html = $this->homeHtml($website);
        $this->assertSame(1, substr_count($html, 'wd-card-media-stack'), 'only the booth with extra photos renders the stack');
        $this->assertNotNull($this->section($sections, 'badges'));
        $this->dumpIfRequested('photo_booth_reference_kaleb', $website);
    }

    // ------------------------------------------------------------------ Booths

    public function test_booths_intro_collage_uses_two_distinct_photos_and_a_hashtag_from_the_business_name(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_booths', 6);

        $intro = $this->section($sections, 'intro');
        $this->assertTrue($intro['data']['collage']);
        $this->assertNotEmpty($intro['data']['image']);
        $this->assertNotEmpty($intro['data']['image_secondary']);
        $this->assertNotSame($intro['data']['image'], $intro['data']['image_secondary'], 'the same photo is never repeated to fill the collage');
        $this->assertNotSame($sections[0]['data']['background_image'] ?? null, $intro['data']['image_secondary']);
        $this->assertSame('#GLOWBOOTHS', $intro['data']['accent_tag'], 'derived from the canonical business name');

        $html = $this->homeHtml($website);
        $this->assertStringContainsString('wd-collage', $html);
        $this->assertStringContainsString('wd-collage-tag', $html);
        $this->dumpIfRequested('photo_booth_reference_booths', $website);
    }

    /** @return array<string, array{0: int}> */
    public static function scarcePhotoCounts(): array
    {
        return ['one photo' => [1], 'two photos (hero + one)' => [2]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scarcePhotoCounts')]
    public function test_booths_collage_falls_back_to_a_single_photo_when_two_distinct_photos_are_not_available(int $photos): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_booths', $photos);

        $intro = $this->section($sections, 'intro');
        $this->assertArrayNotHasKey('image_secondary', $intro['data'], 'no second photo, and certainly not a duplicate');
        $this->assertStringNotContainsString('website-image-text-media wd-collage', $this->homeHtml($website), 'no collage markup');
    }

    // ---------------------------------------------------------------- Greenbelt

    public function test_greenbelt_ticker_lists_the_real_event_types_with_an_aria_hidden_loop_copy(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_greenbelt', 6, 0, [], 'Now booking 2026 and 2027');

        $ticker = $this->section($sections, 'marquee');
        $this->assertSame('trust_strip', $ticker['type']);
        $this->assertSame(['Weddings', 'Corporate Events'], $ticker['data']['facts'], 'exactly the owner\'s event types, in order');

        $html = $this->homeHtml($website);
        $this->assertStringContainsString('data-testid="event-marquee"', $html);
        $this->assertSame(1, substr_count($html, 'wd-marquee-copy'), 'one hidden loop copy');
        $this->assertMatchesRegularExpression('/<ul class="wd-marquee-list wd-marquee-copy" aria-hidden="true">/', $html);
        // The text facts strip is not stamped in addition.
        $this->assertSame(1, substr_count($html, 'website-trust-strip'));
        $this->dumpIfRequested('photo_booth_reference_greenbelt', $website);
    }

    public function test_greenbelt_has_no_ticker_with_fewer_than_two_event_types(): void
    {
        [, $sections] = $this->generate('photo_booth_reference_greenbelt', 6, 0, ['event_types' => fn () => $this->continueStep('event_types', ['items' => [
            ['key' => 'e-w', 'name' => 'Weddings', 'description' => 'Wedding fun.', 'preset' => 'weddings', 'visible' => '1'],
        ]])]);

        $this->assertNull($this->section($sections, 'marquee'), 'a single category is not a ticker');
    }

    public function test_greenbelt_promo_strip_gets_a_photo_tile_that_is_not_the_hero(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_greenbelt', 6, 0, [], 'Now booking 2026 and 2027');

        $strip = $this->section($sections, 'strip');
        $this->assertSame('cta', $strip['type']);
        $this->assertSame('Now booking 2026 and 2027', $strip['data']['heading'], 'the owner\'s own announcement text');
        $this->assertNotEmpty($strip['data']['image']);
        $this->assertNotSame($sections[0]['data']['background_image'] ?? null, $strip['data']['image']);
        $this->assertNotEmpty($strip['data']['buttons'], 'a functional CTA');

        $html = $this->homeHtml($website);
        $this->assertStringContainsString('wd-cta-has-photo', $html);
        $this->assertStringContainsString('wd-cta-photo', $html);
    }

    public function test_greenbelt_promo_strip_has_no_photo_tile_when_there_is_no_spare_photo(): void
    {
        [$website, $sections] = $this->generate('photo_booth_reference_greenbelt', 1, 0, [], 'Now booking 2026 and 2027');

        $this->assertArrayNotHasKey('image', $this->section($sections, 'strip')['data']);
        $this->assertStringNotContainsString('wd-cta-has-photo', $this->homeHtml($website));
    }

    // ---------------------------------------------------------- compatibility

    public function test_canonical_templates_are_unaffected_by_the_signature_components(): void
    {
        [$website, $sections] = $this->generate('photo_booth_modern', 6, 2);

        $json = json_encode($sections);
        foreach (['"ref":"badges"', '"ref":"marquee"', 'image_secondary', '"collage"', 'extra_images', '"editorial"', 'accent_tag'] as $needle) {
            $this->assertStringNotContainsString($needle, (string) $json, "{$needle} leaked into a canonical template");
        }

        $html = $this->homeHtml($website);
        foreach (['wd-ref-badges', 'wd-marquee', 'wd-collage', 'wd-card-media-stack', 'wd-cta-has-photo'] as $class) {
            $this->assertStringNotContainsString($class, $html);
        }
        // Even there, badge-category images never become the hero or a gallery photo.
        $this->assertNotContains($sections[0]['data']['background_image'] ?? null, $this->badgeUids);
    }

    public function test_publish_snapshot_collects_the_new_image_references(): void
    {
        $method = new \ReflectionMethod(\App\Library\Website\WebsiteSnapshotBuilder::class, 'assetUidsIn');
        $method->setAccessible(true);
        $builder = app(\App\Library\Website\WebsiteSnapshotBuilder::class);

        $this->assertEqualsCanonicalizing(['a', 'b'], $method->invoke($builder, \App\Enums\Website\WebsiteSectionType::ImageText, ['image' => 'a', 'image_secondary' => 'b']));
        $this->assertSame(['c'], $method->invoke($builder, \App\Enums\Website\WebsiteSectionType::Cta, ['image' => 'c']));
        $this->assertEqualsCanonicalizing(['m', 'x1', 'x2'], $method->invoke($builder, \App\Enums\Website\WebsiteSectionType::Services, ['items' => [['image' => 'm', 'extra_images' => ['x1', 'x2']]]]));
    }
}
