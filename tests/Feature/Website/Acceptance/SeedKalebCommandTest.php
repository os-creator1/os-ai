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
 * Fills a business through the `website:seed-kaleb` command (the same inputs the acceptance build enters through the wizard), then clicks Generate. Needs KALEB_ASSETS=/dir (the archive + SHA256SUMS, never committed); skipped
 * without it. KALEB_DUMP=/dir writes every rendered page and its images for the visual comparison. No AI provider is ever called.
 */
final class SeedKalebCommandTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedGuidedWizard();
        $this->publicRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaleb-seed-' . uniqid();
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

    public function test_the_command_fills_a_business_and_generate_builds_the_reference_site(): void
    {
        $assets = (string) getenv('KALEB_ASSETS');
        if ($assets === '' || ! is_file($assets . '/SHA256SUMS')) {
            $this->markTestSkipped('KALEB_ASSETS is not set.');
        }
        $in = KalebReferenceInputs::all();
        $this->tenant(['name' => $in['business']['name']], $in['location'], false);
        $this->formsPipeline($this->business);
        $form = $this->makeForm($this->business, ['name' => 'Check Availability'], true);
        app(FormManager::class)->update($this->business, $form, $this->leadFormInput(['create_opportunity' => true]));
        $blueprint = NicheBlueprint::query()->first() ?? NicheBlueprint::create(['key' => 'test_niche', 'display_name' => 'Test niche', 'broad_industry' => 'photo_booth_service']);
        (new BusinessBlueprintComponentInstallation())->forceFill([
            'business_id' => $this->business->id, 'blueprint_id' => $blueprint->id, 'component_key' => 'pb3_form_lead', 'component_type' => 'form',
            'installed_from_version' => 1, 'state' => 'installed', 'required_feature_key' => 'forms', 'installed_record_id' => $form->id,
        ])->save();
        app(FormManager::class)->setDeployment($this->business, $form, $this->business->primaryLocation()->firstOrFail(), true, FormDeploymentSource::Website);

        // A dry run writes nothing.
        $this->artisan('website:seed-kaleb', ['business' => $this->business->uid, '--assets' => $assets])->assertSuccessful();
        $this->assertSame(0, \App\Models\QuestionnaireResponse::where('business_id', $this->business->id)->count());

        // A business that already has a generated website is refused, and --replace deletes that site before filling the wizard.
        $old = Website::create(['business_id' => $this->business->id, 'name' => 'Old site', 'status' => 'draft']);
        \App\Models\WebsitePage::create(['website_id' => $old->id, 'title' => 'Home', 'slug' => null, 'is_home' => true, 'sections' => [], 'sort_order' => 0, 'noindex' => false]);
        $articleId = \Illuminate\Support\Facades\DB::table('website_articles')->insertGetId(['uid' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $this->business->id, 'website_id' => $old->id, 'title' => 'Old post', 'slug' => 'old-post', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('website_article_slug_history')->insert(['website_article_id' => $articleId, 'website_id' => $old->id, 'slug' => 'older-post', 'created_at' => now()]);
        $this->artisan('website:seed-kaleb', ['business' => $this->business->uid, '--assets' => $assets, '--apply' => true])->assertFailed();
        $this->assertTrue(Website::whereKey($old->id)->exists(), 'without --replace the old site is untouched');
        $this->assertSame(0, \App\Models\QuestionnaireResponse::where('business_id', $this->business->id)->count());
        $this->artisan('website:seed-kaleb', ['business' => $this->business->uid, '--assets' => $assets, '--apply' => true, '--replace' => true])->assertSuccessful();
        $this->assertFalse(Website::whereKey($old->id)->exists(), '--replace deleted the old site');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('website_articles')->where('website_id', $old->id)->count(), 'its articles went with it');

        $this->post($this->url('generate'), ['answers_revision' => $this->wizardSession()->answers_revision])->assertRedirect();
        $website = Website::where('business_id', $this->business->id)->firstOrFail();
        $this->assertSame('photo_booth_reference_kaleb', $website->template_key);
        $slugs = $website->pages()->pluck('slug')->all();
        foreach (['serving-petal-ms', 'wedding-photo-booth-photo-booth-rental', 'gallery', 'backdrops'] as $slug) {
            $this->assertContains($slug, $slugs);
        }
        $home = $website->pages()->where('is_home', true)->firstOrFail();
        $this->assertSame('hero', $home->sections[0]['type']);

        // The "Check Availability" CTA opens the availability page, which embeds this business's own Check Availability form.
        app(\App\Library\Website\WebsiteSearchVisibility::class)->release($website);
        app(\App\Library\Website\WebsitePublisher::class)->publish($website->fresh(), $this->platformAdminId());
        $website->refresh();
        $deployment = \App\Models\FormDeployment::query()->where('form_id', $form->id)->firstOrFail();
        $page = $this->get(route('public.website.page', [$website->public_id, 'photo-booth-contact']));
        $page->assertOk();
        $this->assertStringContainsString('/sites/' . $website->public_id . '/photo-booth-contact', $this->get(route('public.website.home', $website->public_id))->getContent(), 'the home CTA links to the availability page');
        $this->assertMatchesRegularExpression('#<iframe[^>]*src="[^"]*/forms/' . preg_quote((string) $deployment->uid, '#') . '"#', $page->getContent(), 'the availability page embeds this business\'s Check Availability form');
        $this->get('/forms/' . $deployment->uid)->assertOk()->assertSee('<form', false);

        // KALEB_DUMP=/dir writes every rendered page and its images for the visual comparison.
        if (($dir = (string) getenv('KALEB_DUMP')) !== '') {
            $this->dump($website->fresh(), $dir);
        }
    }

    private function dump(Website $website, string $dir): void
    {
        app(\App\Library\Website\WebsiteSearchVisibility::class)->release($website);
        app(\App\Library\Website\WebsitePublisher::class)->publish($website->fresh(), $this->platformAdminId());
        $website->refresh();
        @mkdir($dir, 0755, true);
        foreach ($website->publishedRevision->snapshot['pages'] as $page) {
            $isHome = ! empty($page['is_home']);
            $response = $isHome ? $this->get(route('public.website.home', $website->public_id)) : $this->get(route('public.website.page', [$website->public_id, $page['slug']]));
            $this->assertSame(200, $response->getStatusCode(), 'public page ' . ($page['slug'] ?? '(home)') . ' failed');
            file_put_contents($dir . '/' . ($isHome ? 'home' : preg_replace('/[^a-z0-9]+/i', '-', (string) $page['slug'])) . '.html', $response->getContent());
        }
        exec('rm -rf ' . escapeshellarg($dir . '/images') . '; cp -r ' . escapeshellarg($this->publicRoot) . '/images ' . escapeshellarg($dir) . '/images 2>&1');
        if (is_dir($dir . '/images/images')) {
            exec('cp -r ' . escapeshellarg($dir . '/images/images/.') . ' ' . escapeshellarg($dir . '/images/'));
        }
    }
}
