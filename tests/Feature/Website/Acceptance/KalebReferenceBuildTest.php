<?php

namespace Tests\Feature\Website\Acceptance;

use App\Library\Website\WebsiteAiGenerationClient;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use App\Enums\Forms\FormDeploymentSource;
use App\Library\Forms\FormManager;
use App\Models\BusinessBlueprintComponentInstallation;
use App\Models\NicheBlueprint;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\Feature\Website\Concerns\CreatesWebsiteFixtures;
use Tests\Feature\Website\Concerns\DrivesGuidedWizard;
use Tests\Support\WebsiteAcceptance\KalebReferenceInputs;
use Tests\TestCase;

/**
 * Builds the Kaleb reference website through the REAL setup wizard (answers -> saved data -> generated sections -> rendered pages) in an
 * isolated local business, from the original asset archive. Needs KALEB_ASSETS=/dir (the archive + SHA256SUMS, never committed); skipped
 * without it. KALEB_DUMP=/dir writes every rendered page and its images for the visual comparison. No AI provider is ever called.
 */
final class KalebReferenceBuildTest extends TestCase
{
    use RefreshDatabase;
    use CreatesWebsiteFixtures, CreatesFormsFixtures, DrivesGuidedWizard {
        DrivesGuidedWizard::tenant insteadof CreatesFormsFixtures;
        CreatesWebsiteFixtures::ensureRequiredAppConfigRowsExist insteadof CreatesFormsFixtures;
        CreatesWebsiteFixtures::platformAdminId insteadof CreatesFormsFixtures;
        CreatesWebsiteFixtures::createCustomer insteadof CreatesFormsFixtures;
        CreatesWebsiteFixtures::businessAttributes insteadof CreatesFormsFixtures;
        CreatesWebsiteFixtures::createBusinessWithWorkspace insteadof CreatesFormsFixtures;
        CreatesWebsiteFixtures::assignPaidPlanFixture insteadof CreatesFormsFixtures;
    }

    private string $publicRoot = '';

    private string $assets = '';
    /** @var array<string, string> Original filename to UID returned by the wizard upload. */
    private array $pagePhotoUids = [];

    private function requireArchive(): void
    {
        if ($this->assets === '' || ! is_file($this->assets . '/SHA256SUMS')) {
            $this->markTestSkipped('KALEB_ASSETS (original asset archive with SHA256SUMS) is not set.');
        }
    }

    /** The live lead-form deployment of the isolated business. */
    private $deployment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assets = (string) getenv('KALEB_ASSETS');
        $this->seedGuidedWizard();
        $this->publicRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaleb-build-' . uniqid();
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

    private function file(string $name): UploadedFile
    {
        $path = $this->assets . '/' . $name;
        if ($this->assets === '' || ! is_file($path)) {
            // No archive (or a name that is not in it): an authorised fixture photo, never another business's picture.
            return \Tests\Support\WebsiteAcceptance\PhotoBoothFixture::jpeg(1600, 1067, $name, crc32($name) % 1000);
        }
        $this->assertFileExists($path);
        // The archive's integrity is verified against SHA256SUMS before any file is used.
        foreach (file($this->assets . '/SHA256SUMS', FILE_IGNORE_NEW_LINES) as $line) {
            [$sum, $file] = preg_split('/\s+/', trim($line), 2);
            if ($file === $name) {
                $this->assertSame($sum, hash_file('sha256', $path), "asset {$name} does not match SHA256SUMS");
            }
        }

        return new UploadedFile($path, $name, mime_content_type($path) ?: 'image/jpeg', null, true);
    }

    protected function uploadPhoto(string $name = 'photo', string $unique = ''): string
    {
        // completeGuidedSetup() uploads three placeholder photos up front that this build's own answers never use; only archive files are used.
        $photo = is_file($this->assets . '/' . $name) ? $this->file($name) : \Tests\Support\WebsiteAcceptance\PhotoBoothFixture::jpeg(900, 700, $name, 1);
        $response = $this->jpost($this->url('backdrop-image.upload'), ['photo' => $photo, 'name' => $name]);
        $this->assertSame(200, $response->getStatusCode(), "photo upload of {$name} failed: " . $response->getContent());

        return (string) $response->json('path');
    }

    private function uploadGallery(array $names, ?string $category = null, bool $cover = false): array
    {
        $uids = [];
        foreach ($names as $name) {
            $payload = ['photos' => [$this->file($name)]] + ($category !== null ? ['category_tag' => $category] : []);
            $response = $this->withHeaders(['Accept' => 'application/json'])->post($this->url('gallery.upload'), $payload);
            $this->assertSame(200, $response->getStatusCode(), "gallery upload of {$name} failed: " . $response->getContent());
            $uids[] = (string) $response->json('assets.0.uid');
        }
        if ($cover && $uids !== []) {
            $this->jpost(route('customer.workspaces.businesses.website.setup.gallery.update', [$this->workspace->uid, $this->business->uid, $uids[0]]), ['is_cover' => '1'])->assertOk();
        }

        return $uids;
    }

    /** Drives the wizard exactly as an owner would, then clicks Generate. @return Website the generated draft */
    private function buildKaleb(array $in): Website
    {
        $this->tenant(['name' => $in['business']['name']], $in['location']);
        $b = $in['booth'];
        // The business's own Website-source Forms deployment ("Check Availability"), live before the site is generated.
        $this->formsPipeline($this->business);
        $form = $this->makeForm($this->business, ['name' => 'Check Availability'], true);
        app(FormManager::class)->update($this->business, $form, $this->leadFormInput(['create_opportunity' => true]));
        $blueprint = NicheBlueprint::query()->first() ?? NicheBlueprint::create(['key' => 'test_niche', 'display_name' => 'Test niche', 'broad_industry' => 'photo_booth_service']);
        (new BusinessBlueprintComponentInstallation())->forceFill([
            'business_id' => $this->business->id, 'blueprint_id' => $blueprint->id, 'component_key' => 'pb3_form_lead', 'component_type' => 'form',
            'installed_from_version' => 1, 'state' => 'installed', 'required_feature_key' => 'forms', 'installed_record_id' => $form->id,
        ])->save();
        $this->deployment = app(FormManager::class)->setDeployment($this->business, $form, $this->business->primaryLocation()->firstOrFail(), true, FormDeploymentSource::Website);
        $boothRow = ['key' => 'k-mirror', 'name' => $b['name'], 'description' => $b['description'], 'preset' => 'mirror', 'visible' => '1',
            'image_path' => $this->uploadPhoto($b['cover']), 'extra_image_paths' => array_map(fn ($n) => $this->uploadPhoto($n), $b['extras'])];
        $eventRows = array_map(
            fn ($name, $i) => ['key' => 'e-' . $i, 'name' => $name, 'description' => '', 'preset' => ['weddings', 'corporate', 'private_parties'][$i], 'visible' => '1'],
            $in['events'], array_keys($in['events']));
        $this->completeGuidedSetup([
            'business_name' => fn () => $this->continueBasics(['business_name' => $in['business']['name'], 'phone' => $in['business']['phone'], 'email' => $in['business']['email']]),
            'base_location' => fn () => $this->continueStep('base_location', ['value' => $in['location']]),
            'service_area_cities' => fn () => $this->continueStep('service_area_cities', ['value' => $in['cities']]),
            'booth_services' => fn () => $this->continueStep('booth_services', ['items' => [$boothRow]]),
            'event_types' => fn () => $this->continueStep('event_types', ['items' => $eventRows]),
            'pricing_strategy' => fn () => $this->continueStep('pricing_strategy', ['value' => 'custom_quote']),
            'packages' => null,
            'addons' => null,
            'offers_backdrops' => fn () => $this->continueStep('offers_backdrops', ['value' => '1']),
            'backdrops' => fn () => $this->continueStep('backdrops', ['items' => array_merge(
                array_map(fn ($f, $i) => ['key' => 'b' . $i, 'name' => $f['name'], 'description' => $f['description'], 'category' => empty($in['backdrop_catalog']) ? 'backdrop' : 'package_example', 'image_path' => $this->uploadPhoto($f['photo']), 'availability' => '1'], $in['features'], array_keys($in['features'])),
                array_map(fn ($f, $i) => ['key' => 'c' . $i, 'name' => $f['name'], 'description' => $f['description'], 'category' => 'backdrop', 'alt_text' => $f['alt'], 'image_path' => $this->uploadPhoto($f['photo']), 'availability' => '1'], $in['backdrop_catalog'] ?? [], array_keys($in['backdrop_catalog'] ?? []))
            )]),
            'about_story' => fn () => $this->continueStep('about_story', ['value' => $in['about']]),
            'advantages' => fn () => $this->continueStep('advantages', ['value' => []]),
            'testimonials' => fn () => $this->continueStep('testimonials', ['items' => $in['testimonials']]),
            'faq_items' => fn () => $this->continueStep('faq_items', ['items' => $in['faq']]),
        ]);
        // The Luxury design is chosen before the large gallery is uploaded (its higher photo limit applies once it is the website's design).
        Website::where('business_id', $this->business->id)->update(['template_key' => 'photo_booth_reference_kaleb']);
        $this->uploadGallery($in['gallery'], null, true);
        $this->uploadGallery($in['badges'], 'award_badge');
        $this->uploadGallery($in['icons'], 'section_icon');
        $this->uploadGallery([$in['closing_background']], 'closing_background');
        $this->jpost($this->url('logo.upload'), ['logo' => $this->file($in['logo']), 'logo_alt' => $in['business']['name']])->assertOk();
        foreach ($in['copy'] as $step => $value) {
            $this->continueStep($step, ['value' => $value])->assertOk();
        }

        $this->enterPageContent($in, $boothRow, $eventRows);

        Website::where('business_id', $this->business->id)->update(['template_key' => 'photo_booth_reference_kaleb']);
        $this->post($this->url('generate'), ['answers_revision' => $this->wizardSession()->answers_revision])->assertRedirect();
        $attempt = \App\Models\WebsiteGuidedGenerationAttempt::query()->latest('id')->first();
        $this->assertTrue($attempt !== null && $attempt->status === 'succeeded' || $attempt?->status === 'completed' || Website::where('business_id', $this->business->id)->firstOrFail()->pages()->exists(), 'generation failed: ' . json_encode($attempt?->only(['status', 'failure_reason'])));

        return Website::where('business_id', $this->business->id)->firstOrFail();
    }

    /**
     * The owner's per-page content and legal documents, entered through the same wizard screens an owner uses (each event type, area and
     * booth carries its own page content; the photos are chosen from the gallery just uploaded).
     */
    private function enterPageContent(array $in, array $boothRow, array $eventRows): void
    {
        $pages = $in['page_content'] ?? [];

        if ($pages !== []) {
            // The reference's own Gallery page lists 37 event photos in its own order; they are uploaded after the page photos.
            $files = array_values(array_unique(array_merge(KalebReferenceInputs::pagePhotoFiles($pages), $in['gallery_page'] ?? [])));

            $shapes = KalebReferenceInputs::galleryPageShapes();
            $uids = [];
            foreach ($files as $file) {
                $uids[$file] = $this->uploadGallery([$file], isset($shapes[$file]) ? 'tile_' . $shapes[$file] : null)[0];
                // The renditions the reference serves for this photo at tablet (900px) and phone (768px) widths, supplied by the owner, stored as they are.
                foreach (['r900', 'r768'] as $rendition) {
                    $name = str_replace('-r1200.webp', "-{$rendition}.webp", $file);
                    if ($name !== $file && is_file($this->assets . '/' . $name)) {
                        $res = $this->withHeaders(['Accept' => 'application/json'])->post(route('customer.workspaces.businesses.website.setup.gallery.update', [$this->workspace->uid, $this->business->uid, $uids[$file]]), ['rendition' => $this->file($name)]);
                        $this->assertSame(200, $res->getStatusCode(), "rendition {$name} was refused: " . $res->getContent());
                    }
                }
            }
            $this->pagePhotoUids = $uids;
            $json = function (string $key) use ($pages, $uids): string {
                $c = $pages[$key] ?? [];
                foreach (array_merge(['hero_photo', 'cta_photo'], array_filter(array_keys($c), fn ($k) => str_starts_with($k, 'row_photo_') || str_starts_with($k, 'row_mobile_'))) as $photo) {
                    if (isset($c[$photo])) {
                        $c[$photo] = $uids[$c[$photo]];
                    }
                }
                foreach (['photos', 'booth_photos'] as $listKey) {
                    if (isset($c[$listKey])) {
                        $c[$listKey] = array_map(fn ($file) => $uids[$file], $c[$listKey]);
                    }
                }

                return json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            };

            $this->continueStep('booth_services', ['items' => [$boothRow + ['page_content' => $json('booth:' . $boothRow['name'])]]])->assertOk();
            $this->continueStep('event_types', ['items' => array_map(fn (array $row) => $row + ['page_content' => $json('event:' . $row['name'])], $eventRows)])->assertOk();
            $this->continueStep('service_area_cities', [
                'value' => $in['cities'],
                'page_details' => array_map(fn (string $city) => $json('area:' . trim(explode(',', $city)[0])), $in['cities']),
            ])->assertOk();
        }

        foreach ($in['legal'] ?? [] as $kind => $document) {
            foreach (['title', 'body'] as $part) {
                $response = $this->continueStep('legal_' . $kind . '_' . $part, ['value' => $document[$part]]);
                $this->assertSame(200, $response->getStatusCode(), 'legal ' . $kind . ' ' . $part . ': ' . $response->getContent());
            }
        }
    }

    /** Publishes inside the isolated test database and writes the PUBLIC pages (no preview banner), as a visitor would see them. */
    private function dump(Website $website, string $dir): void
    {
        app(\App\Library\Website\WebsiteSearchVisibility::class)->release($website);
        app(\App\Library\Website\WebsitePublisher::class)->publish($website->fresh(), $this->platformAdminId());
        $website->refresh();

        @mkdir($dir, 0755, true);
        foreach ($website->publishedRevision->snapshot['pages'] as $page) {
            $isHome = ! empty($page['is_home']);
            $response = $isHome ? $this->get(route('public.website.home', $website->public_id)) : $this->get(route('public.website.page', [$website->public_id, $page['slug']]));
            $this->assertSame(200, $response->getStatusCode(), 'public page ' . ($page['slug'] ?? '(home)') . ' failed: ' . ($response->exception?->getMessage() ?? $response->getContent()));
            file_put_contents($dir . '/' . ($isHome ? 'home' : preg_replace('/[^a-z0-9]+/i', '-', (string) $page['slug'])) . '.html', $response->getContent());
        }
        exec('rm -rf ' . escapeshellarg($dir . '/images') . '; cp -r ' . escapeshellarg($this->publicRoot) . '/images ' . escapeshellarg($dir) . '/images 2>&1');
        if (is_dir($dir . '/images/images')) {
            exec('cp -r ' . escapeshellarg($dir . '/images/images/.') . ' ' . escapeshellarg($dir . '/images/'));
        }
    }

    public function test_the_kaleb_reference_site_is_built_from_the_wizard(): void
    {
        $this->requireArchive();
        $website = $this->buildKaleb(KalebReferenceInputs::all());
        $home = $website->pages()->where('is_home', true)->firstOrFail();
        $this->assertNotEmpty($home->sections);
        $this->assertSame('hero', $home->sections[0]['type']);

        // The award badge GIF (the reference's own rendition, a single frame) is stored and served as the very same file: identical bytes, the same frame timing.
        $source = file_get_contents($this->assets . '/2488d1e3-0af3-44da-b68d-ee6d1c537f61.gif');
        $badge = $website->assets()->where('category_tag', 'award_badge')->where('mime_type', 'image/gif')->firstOrFail();
        $stored = file_get_contents(public_path($badge->path));
        $this->assertSame(hash('sha256', $source), hash('sha256', $stored), 'the badge GIF is stored byte for byte');
        $timing = function (string $gif): array {
            preg_match_all('/\x21\xF9\x04.(..)/s', $gif, $m);

            return array_map(fn (string $d) => unpack('v', $d)[1], $m[1]);
        };
        $this->assertSame($timing($source), $timing($stored), 'every frame keeps its delay');
        $published = $this->publicPages($website);
        $home = $published[''];
        $this->assertStringContainsString('HASH.gif', $home, 'the GIF badge is served as a GIF (the page output has its content hashes normalised)');

        // Every one of the reference Gallery's 37 photos survives upload -> save -> generation, each exactly once, with its tile shape.
        $expected = KalebReferenceInputs::all()['gallery_page'];
        $this->assertCount(37, $expected);
        $galleryPage = $website->pages()->where('slug', 'gallery')->firstOrFail();
        $grid = collect($galleryPage->sections)->first(fn ($s) => $s['type'] === 'gallery' && ! empty($s['data']['items'][0]['shape'] ?? null));
        $this->assertNotNull($grid, 'The Gallery page carries the owner photos as shaped tiles.');
        $this->assertCount(37, $grid['data']['items']);
        $this->assertCount(37, array_unique(array_column($grid['data']['items'], 'image')), 'No photo is repeated or dropped.');
        $this->assertSame(
            array_map(fn (string $file): string => $this->pagePhotoUids[$file], $expected),
            array_column($grid['data']['items'], 'image'),
            'The generated Gallery must preserve the reference photo sequence.'
        );

        // A destination page's "Areas we serve" list is bound to the generated place pages exactly like the home page's (full place identities).
        $areasOf = fn ($page) => collect($page->sections)->first(fn ($sec) => ($sec['data']['ref'] ?? null) === 'areas')['data']['items'] ?? null;
        $homeAreas = $areasOf($website->pages()->where('is_home', true)->firstOrFail());
        $petalAreas = $areasOf($website->pages()->where('slug', 'serving-petal-ms')->firstOrFail());
        $this->assertNotEmpty($homeAreas);
        $this->assertSame($homeAreas, $petalAreas, 'a destination page lists and links the places exactly as the home page does');

        // Each city's own availability paragraph survives submission, save and generation verbatim (the full text, not cut at any limit).
        foreach (KalebReferenceInputs::all()['page_content'] as $key => $content) {
            if (! str_starts_with($key, 'area:') || empty($content['availability_body'])) {
                continue;
            }
            $page = $website->pages()->where('title', 'like', '%' . trim(explode(',', explode(':', $key, 2)[1])[0]) . '%')->get()->first(fn ($p) => str_starts_with((string) $p->slug, 'serving-'));
            $this->assertNotNull($page, "{$key} has its page");
            $strip = collect($page->sections)->first(fn ($sec) => ($sec['data']['ref'] ?? null) === 'availability');
            $this->assertSame($content['availability_body'], $strip['data']['body'] ?? null, "{$key}: the availability paragraph is published exactly as written");
        }

        // Each Gallery tile offers the owner's own renditions beside the stored original (768w, 900w and the original 1200w), the original staying the fallback.
        $tiles = substr_count($published['gallery'], ' 768w, ');
        $this->assertGreaterThanOrEqual(37, $tiles, 'every Gallery photo carries its supplied renditions');
        $this->assertStringContainsString('(max-width: 767px) 768px, (max-width: 1199px) 900px, 1200px', $published['gallery']);

        if (($out = getenv('KALEB_DUMP')) !== false && $out !== '') {
            $this->dump($website, $out);
        }
    }

    /** @return array<string, string> slug ('' = home) => normalised public HTML, after publishing inside the isolated database */
    private function publicPages(Website $website): array
    {
        app(\App\Library\Website\WebsiteSearchVisibility::class)->release($website);
        app(\App\Library\Website\WebsitePublisher::class)->publish($website->fresh(), $this->platformAdminId());
        $website->refresh();
        $out = [];
        foreach ($website->publishedRevision->snapshot['pages'] as $page) {
            $isHome = ! empty($page['is_home']);
            $response = $isHome ? $this->get(route('public.website.home', $website->public_id)) : $this->get(route('public.website.page', [$website->public_id, $page['slug']]));
            $this->assertSame(200, $response->getStatusCode(), 'public page ' . ($page['slug'] ?? '(home)') . ' failed');
            $out[$isHome ? '' : (string) $page['slug']] = self::normalise($response->getContent());
        }
        ksort($out);

        return $out;
    }

    /** Removes only what legitimately differs between two businesses/runs (ids, hashes, tokens, the random analytics key). */
    private static function normalise(string $html): string
    {
        $html = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', 'UUID', $html);
        $html = preg_replace('#/business(?:es)?/[0-9a-f]{13}#', '/business/BID', (string) $html);
        $html = preg_replace('/[0-9a-f]{64}/', 'HASH', (string) $html);
        $html = preg_replace('/"key":"[a-z0-9]{24}"/', '"key":"AK"', (string) $html);
        $html = preg_replace('/name="_token" value="[^"]*"/', 'name="_token" value="T"', (string) $html);

        return (string) $html;
    }

    public function test_two_clean_builds_from_identical_inputs_give_identical_pages(): void
    {
        $this->requireArchive();
        $in = KalebReferenceInputs::all();

        $first = $this->publicPages($this->buildKaleb($in));
        $second = $this->publicPages($this->buildKaleb($in));

        $this->assertSame(array_keys($first), array_keys($second), 'the same page set');
        foreach ($first as $slug => $html) {
            $this->assertSame($html, $second[$slug], "page '/{$slug}' differs between two clean builds");
        }
        $this->assertNotEmpty($first['']);
    }

    /**
     * The owner's per-page content is entered in the wizard, generated into the page, shown again when the owner reopens the step,
     * saved again unchanged and rebuilt: every field (including the call to action's small line, note and background photo and the
     * ordered photo strip) comes through each step, in the same order, and the rebuilt page is the same page.
     */
    public function test_page_content_survives_save_generate_reopen_save_and_rebuild(): void
    {
        $this->withoutMix();
        $in = KalebReferenceInputs::otherBusiness();
        $in['cities'] = ['Stillwater, OK', 'Perkins, OK', 'Cushing, OK'];
        $in['page_content'] = [
            'area:Perkins' => [
                'hero_eyebrow' => 'Hello Perkins', 'hero_headline' => 'Booths In Perkins', 'hero_text' => "First line of text.\nSecond line.", 'hero_photo' => 'rt-hero.jpg',
                'intro_heading' => 'Perkins *Parties*', 'intro_body' => 'Owner words about Perkins parties.',
                'availability_heading' => 'Dates In Perkins', 'availability_body' => 'Book early.', 'photos' => ['rt-c.jpg', 'rt-a.jpg', 'rt-b.jpg'],
                'features_heading' => 'Perkins Features', 'features_rows' => "Warm Walls\nA soft wall.\n\nProps Box\nHats and signs.",
                'content' => "## Why Perkins\n\nParagraph one.\n\nParagraph two.", 'closing_content' => "## Venues\n\n- [Perkins Hall](https://example.com/hall): A hall in town.",
                'faq_heading' => 'Perkins FAQs', 'faqs' => "Q: Do you come to Perkins?\nA: Yes.\n\nQ: How early?\nA: A month.",
                'cta_eyebrow' => 'Few dates left', 'cta_heading' => 'Book Perkins Now', 'cta_note' => 'See you soon', 'cta_photo' => 'rt-cta.jpg',
                // Row 1 has its own desktop photo and a different phone photo; row 2 only a phone photo (desktop keeps its original).
                'row_photo_1' => 'rt-a.jpg', 'row_mobile_1' => 'rt-b.jpg', 'row_mobile_2' => 'rt-c.jpg',
            ],
            'event:Birthday Rental' => ['hero_headline' => 'Birthday Booths', 'booth_heading' => 'The Birthday Booth'],
            'booth:Harbor Light Mirror' => ['hero_headline' => 'The Mirror Booth'],
        ];
        $in['legal'] = ['privacy' => ['title' => 'Our Privacy', 'body' => "Intro text.\n\n## 1. Data\n\n- Name\n- [Mail us](mailto:hello@harborlight.example)"]];
        $in['gallery_page'] = [];

        $site = $this->buildKaleb($in);
        $pageOf = fn (string $slug) => $site->pages()->where('slug', $slug)->firstOrFail();
        $find = fn (array $sections, string $type, ?string $ref = null) => (collect($sections)->first(fn ($s) => $s['type'] === $type && ($ref === null || ($s['data']['ref'] ?? null) === $ref)) ?? [])['data'] ?? null;
        $pageTitled = fn (string $title) => $site->pages()->where('title', $title)->firstOrFail();

        // 1. Generated: the owner's words are on the page, in the design's order.
        $perkins = $pageOf('serving-perkins-ok');
        $hero = $find($perkins->sections, 'hero');
        $this->assertSame('Booths In Perkins', $hero['heading']);
        $this->assertSame('Hello Perkins', $hero['eyebrow']);
        $this->assertSame("First line of text.\nSecond line.", $hero['subheading']);
        $this->assertNotEmpty($hero['background_image']);
        $this->assertSame('Perkins *Parties*', $find($perkins->sections, 'cta', 'intro')['heading']);
        $strip = $find($perkins->sections, 'cta', 'availability');
        $this->assertCount(3, $strip['strip_images']);
        $rows = $find($perkins->sections, 'backdrops', 'feature-rows');
        $this->assertSame(['Warm Walls', 'Props Box'], array_slice(array_column($rows['items'], 'name'), 0, 2));
        // The strip lists rt-c, rt-a, rt-b in that order; row 1 was given rt-a and row 2's phone photo is rt-b.
        $stripUids = $find($perkins->sections, 'cta', 'availability')['strip_images'];
        $this->assertSame($stripUids[1], $rows['items'][0]['image'], 'row 1 shows the photo the owner chose');
        $this->assertSame($stripUids[2], $rows['items'][0]['mobile_image'], 'row 1 has a different phone photo');
        $this->assertArrayNotHasKey('image', $rows['items'][1], 'row 2 has no desktop override: it keeps its original photo');
        $this->assertSame($stripUids[0], $rows['items'][1]['mobile_image'], 'row 2 has only a phone photo');
        $this->assertSame('Why Perkins', $find($perkins->sections, 'text', 'content')['heading']);
        $this->assertSame('Venues', $find($perkins->sections, 'text', 'venues')['heading']);
        $this->assertSame(['Do you come to Perkins?', 'How early?'], array_column($find($perkins->sections, 'faq')['items'], 'question'));
        $closing = $find($perkins->sections, 'cta', 'closing');
        $this->assertSame(['Few dates left', 'Book Perkins Now', 'See you soon'], [$closing['eyebrow'], $closing['heading'], $closing['note']]);
        $this->assertNotEmpty($closing['image']);
        $this->assertSame('Birthday Booths', $find($pageTitled('Birthday Rental')->sections, 'hero')['heading']);
        $birthdayBooths = $find($pageTitled('Birthday Rental')->sections, 'services', 'booths');
        $this->assertSame('The Birthday Booth', $birthdayBooths['items'][0]['name'] ?? null, 'an event page\'s booth wording edits the first booth card (the event\'s own service uid is not a booth)');
        $this->assertSame('Our Privacy', $pageOf('privacy-policy')->title);
        $this->assertSame('The Mirror Booth', $find($pageTitled('Harbor Light Mirror')->sections, 'hero')['heading']);
        $order = fn (array $sections) => array_values(array_filter(array_map(fn ($s) => $s['data']['ref'] ?? null, $sections)));
        $expected = ['badges', 'intro', 'booths', 'availability', 'feature-rows', 'content', 'faq', 'areas', 'events', 'reviews', 'closing', 'venues'];
        $this->assertSame($expected, array_values(array_intersect($order($perkins->sections), $expected)), 'the design\'s order of bands');

        // 2. Reopen: every step shows what was saved (the photo strip in its order), and saving it unchanged changes nothing.
        // Reopen the finished setup for editing (a new session on the same answers).
        $this->get(route('customer.workspaces.businesses.website.edit-setup', [$this->workspace->uid, $this->business->uid]));
        $before = $this->wizardSession()->answers[\App\Library\Website\Setup\PageContent::ANSWER_KEY];
        $this->assertCount(3, $before['area:perkins-ok']['photos']);
        $this->assertSame($before['area:perkins-ok']['photos'], $strip['strip_images'], 'the strip keeps the owner\'s order');
        foreach (['service_area_cities', 'event_types', 'booth_services'] as $step) {
            $html = $this->get($this->url('step', $step))->assertOk()->getContent();
            $this->assertStringContainsString('data-page-panel', $html, "{$step} shows the page-content panel");
        }
        $service = $this->get($this->url('step', 'service_area_cities'))->getContent();
        $this->assertStringContainsString('Booths In Perkins', html_entity_decode($service), 'the saved headline is shown again');
        $this->assertStringContainsString('Book Perkins Now', html_entity_decode($service));
        $this->assertStringContainsString('data-order="1"', $service, 'the strip is shown in its saved order');
        preg_match_all('/name="page_details\[\]" value="([^"]*)" data-page-json/', $service, $rowsJson);
        $this->continueStep('service_area_cities', ['value' => $in['cities'], 'page_details' => array_map(fn ($v) => html_entity_decode($v, ENT_QUOTES), $rowsJson[1])])->assertOk();
        $this->assertSame($before, $this->wizardSession()->answers[\App\Library\Website\Setup\PageContent::ANSWER_KEY], 'saved again unchanged');

        // 3. Rebuild: the same page again.
        $sectionsBefore = $perkins->sections;
        $this->post($this->url('generate'), ['answers_revision' => $this->wizardSession()->answers_revision])->assertRedirect();
        $this->assertSame($sectionsBefore, $site->pages()->where('slug', 'serving-perkins-ok')->firstOrFail()->sections);

        // 3b. Content saved before service areas kept their region sits under the city alone (area:perkins). Perkins is the only place with that
        // city name, so the legacy entry still loads in the wizard and still builds the same page.
        $this->get(route('customer.workspaces.businesses.website.edit-setup', [$this->workspace->uid, $this->business->uid]));
        $session = $this->wizardSession();
        $answers = $session->answers;
        $key = \App\Library\Website\Setup\PageContent::ANSWER_KEY;
        $answers[$key]['area:perkins'] = $answers[$key]['area:perkins-ok'];
        unset($answers[$key]['area:perkins-ok']);
        $session->forceFill(['answers' => $answers])->save();
        $legacyPage = $this->get($this->url('step', 'service_area_cities'))->getContent();
        $this->assertStringContainsString('Booths In Perkins', html_entity_decode($legacyPage), 'a legacy city-only entry reappears in the wizard');
        $this->post($this->url('generate'), ['answers_revision' => $this->wizardSession()->answers_revision])->assertRedirect();
        $this->assertSame($sectionsBefore, $site->pages()->where('slug', 'serving-perkins-ok')->firstOrFail()->sections, 'and rebuilds the same page');

        // 4. Published: the phone photo is only offered to phones, the chosen photo to everyone else, and an unset row stays as it was.
        $html = $this->publicPages($site)['serving-perkins-ok'];
        $this->assertSame(2, substr_count($html, 'wd-row-photo-phone'), 'rows 1 and 2 have a phone-only photo');
        $this->assertSame(2, substr_count($html, 'wd-row-photo-desktop'), 'row 1 its own desktop photo, row 2 keeps its original photo for desktop');
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'wd-row-photo'));
        if (($out = getenv('KALEB_RT_DUMP')) !== false && $out !== '') {
            $this->dump($site, $out);
        }
    }

    public function test_another_business_gets_the_same_design_with_only_its_own_content(): void
    {
        $other = KalebReferenceInputs::otherBusiness();
        $site = $this->buildKaleb($other);
        $pages = $this->publicPages($site);
        $home = $pages[''];

        // Its own information is there…
        foreach (['Harbor Light Booths', 'Stillwater', 'Harbor Light Mirror', 'Dana P.', 'Studio Anniversary Rental', 'Owner wording for another business.'] as $own) {
            $this->assertStringContainsString($own, $home, "missing its own content: {$own}");
        }
        // …and nothing of the first business leaks into any page of the site.
        foreach ($pages as $slug => $html) {
            $html = str_replace('wd-reference-kaleb', '', $html);   // the template's own scope class is not business content
            foreach (KalebReferenceInputs::tokensOfTheFirstBusiness() as $token) {
                $this->assertStringNotContainsStringIgnoringCase($token, $html, "'{$token}' leaked onto '/{$slug}'");
            }
        }
        // …in the same design: the same reference order of bands and the same template scope.
        $refs = array_values(array_filter(array_map(fn ($section) => $section['data']['ref'] ?? null, $site->pages()->where('is_home', true)->firstOrFail()->sections)));
        $this->assertSame(['intro', 'booths', 'availability', 'feature-rows', 'reviews', 'events', 'areas', 'faq', 'closing'], array_values(array_diff($refs, ['badges'])));
        $this->assertStringContainsString('wd-reference-kaleb', $home);
        $this->assertStringContainsString('Check Availability', $home, 'its own live Forms deployment drives the button');
    }
}
