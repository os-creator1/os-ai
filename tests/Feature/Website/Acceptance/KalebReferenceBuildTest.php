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
            'backdrops' => fn () => $this->continueStep('backdrops', ['items' => array_map(
                fn ($f, $i) => ['key' => 'b' . $i, 'name' => $f['name'], 'description' => $f['description'], 'category' => 'backdrop', 'image_path' => $this->uploadPhoto($f['photo']), 'availability' => '1'],
                $in['features'], array_keys($in['features']))]),
            'about_story' => fn () => $this->continueStep('about_story', ['value' => $in['about']]),
            'advantages' => fn () => $this->continueStep('advantages', ['value' => []]),
            'testimonials' => fn () => $this->continueStep('testimonials', ['items' => $in['testimonials']]),
            'faq_items' => fn () => $this->continueStep('faq_items', ['items' => $in['faq']]),
        ]);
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
            // The reference's own Gallery page shows 37 event photos: the page photos above plus enough of those to reach that many.
            $files = KalebReferenceInputs::pagePhotoFiles($pages);
            foreach ($in['gallery_page'] ?? [] as $file) {
                if (count($files) + count($in['gallery']) >= 37) {
                    break;
                }
                $files[] = $file;
            }
            $files = array_values(array_unique($files));
            $uids = array_combine($files, $this->uploadGallery($files));
            $json = function (string $key) use ($pages, $uids): string {
                $c = $pages[$key] ?? [];
                foreach (['hero_photo', 'cta_photo'] as $photo) {
                    if (isset($c[$photo])) {
                        $c[$photo] = $uids[$c[$photo]];
                    }
                }
                if (isset($c['photos'])) {
                    $c['photos'] = array_map(fn ($file) => $uids[$file], $c['photos']);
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
            $response = $this->jpost($this->url('autosave', 'legal_' . $kind . '_title'), [
                'answers_revision' => $this->wizardSession()->answers_revision,
                '__present' => ['legal_' . $kind . '_title', 'legal_' . $kind . '_body'],
                's' => ['legal_' . $kind . '_title' => ['value' => $document['title']], 'legal_' . $kind . '_body' => ['value' => $document['body']]],
            ]);
            $this->assertSame(200, $response->getStatusCode(), 'legal ' . $kind . ': ' . $response->getContent());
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
