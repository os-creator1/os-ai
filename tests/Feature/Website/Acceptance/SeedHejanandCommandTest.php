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
use Illuminate\Support\Str;
use Tests\Support\WebsiteAcceptance\KalebReferenceInputs;
use Tests\Support\WebsiteAcceptance\HejanandReferenceInputs;
use Tests\TestCase;

/**
 * Modern Moments Studios on the Kaleb template, through `website:seed-kaleb --inputs=ModernMoments` (the same wizard route the owner uses), with only
 * the customer's colours changed. WRITTEN, NOT RUN. The full-build test needs HEJANAND_ASSETS=/dir (photos + SHA256SUMS, never committed) and complete
 * inputs (HejanandReferenceInputs::missingCopy() === []); it is skipped otherwise. HEJANAND_DUMP=/dir writes every rendered page for inspection.
 * No AI provider is ever called.
 */
final class SeedHejanandCommandTest extends TestCase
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
        $this->publicRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hejanand-seed-' . uniqid();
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

    private function fillTenant(array $in)
    {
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

        return $form;
    }

    /** While the customer's photos and logo are not supplied yet, the command says what is missing and refuses to write. Needs no photos. */
    public function test_incomplete_inputs_are_reported_and_never_written(): void
    {
        if (HejanandReferenceInputs::missingCopy() === []) {
            $this->markTestSkipped('The inputs are complete; the full-build test covers them.');
        }
        $empty = $this->publicRoot . '/empty-assets';
        mkdir($empty, 0755, true);
        file_put_contents($empty . '/SHA256SUMS', '');
        $this->fillTenant(HejanandReferenceInputs::all());

        $this->artisan('website:seed-kaleb', ['business' => $this->business->uid, '--assets' => $empty, '--inputs' => 'Hejanand'])->assertSuccessful();
        $this->artisan('website:seed-kaleb', ['business' => $this->business->uid, '--assets' => $empty, '--inputs' => 'Hejanand', '--apply' => true])->assertFailed();
        $this->assertSame(0, \App\Models\QuestionnaireResponse::where('business_id', $this->business->id)->count(), 'nothing was written');
        $this->artisan('website:seed-kaleb', ['business' => $this->business->uid, '--assets' => $empty, '--inputs' => '../Kaleb'])->assertFailed();
    }

    /** The colours the inputs ask for must be plain hex values the Look screen would accept, with readable contrast. */
    public function test_the_theme_is_valid_black_cherry_and_hot_pink(): void
    {
        $theme = HejanandReferenceInputs::all()['theme'];
        $this->assertSame('#E0107A', $theme['brand_color']);
        $this->assertSame('#1B0A12', $theme['dark_bg_color']);
        $this->assertSame('#FCEEF2', $theme['tint_color']);
        foreach ($theme as $key => $hex) {
            $this->assertNotNull(\App\Library\Website\Design\BrandColors::normalize($hex), $key);
        }
        $lum = function (string $hex): float {
            [$r, $g, $b] = array_map(fn ($c) => hexdec($c) / 255, str_split(ltrim($hex, '#'), 2));
            $f = fn ($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;

            return 0.2126 * $f($r) + 0.7152 * $f($g) + 0.0722 * $f($b);
        };
        $ratio = fn (string $a, string $b) => (max($lum($a), $lum($b)) + 0.05) / (min($lum($a), $lum($b)) + 0.05);
        $this->assertGreaterThanOrEqual(4.5, $ratio('#FFFFFF', $theme['brand_color']), 'white text on a brand-coloured button');
        $this->assertGreaterThanOrEqual(3.0, $ratio($theme['brand_color'], $theme['dark_bg_color']), 'brand accent on the dark sections');
        $this->assertGreaterThanOrEqual(4.5, $ratio($theme['dark_bg_color'], $theme['tint_color']), 'dark text on the tint');
    }

    /** Only what the owner's Instagram states is filled in: only photos and the logo are still missing, and no contact detail or review is invented. */
    public function test_the_inputs_hold_only_stated_facts_and_miss_only_photos(): void
    {
        $in = HejanandReferenceInputs::all();
        $this->assertSame('6af1d3226a6dc', HejanandReferenceInputs::BUSINESS_UID);
        $this->assertSame(['name' => 'The Photo Dump Co.'], $in['business'], 'no phone or email was stated');
        $this->assertSame(['Sacramento, CA'], $in['cities']);
        $this->assertSame([], $in['testimonials'], 'the account has no reviews');
        $this->assertSame([], $in['legal'], 'no rental agreement text was supplied');
        $this->assertSame(['Basic Package', 'Deluxe Package', 'Premium Package'], array_column($in['booths'], 'name'));
        $this->assertSame(['Weddings', 'Birthdays', 'Quinceañeras', 'Baby Showers', 'Bridal Showers', 'Corporate Events'], array_column($in['events'], 'name'));
        $missing = HejanandReferenceInputs::missingCopy();
        $this->assertContains('logo file', $missing);
        $this->assertContains('gallery photos (the hero is the first)', $missing);
        foreach ($missing as $line) {
            $this->assertMatchesRegularExpression('/cover$|photos|logo file/', $line, 'only photo fields may still be missing: ' . $line);
        }
        $blob = json_encode($in);
        $this->assertDoesNotMatchRegularExpression('/@[a-z0-9-]+\.(com|net|org)|\(\d{3}\)|\d{3}-\d{3}-\d{4}/i', (string) $blob, 'no invented email or phone');
    }

    public function test_the_command_builds_modern_moments_on_the_kaleb_template_in_the_customers_colours(): void
    {
        $assets = (string) getenv('HEJANAND_ASSETS');
        if ($assets === '' || ! is_file($assets . '/SHA256SUMS')) {
            $this->markTestSkipped('HEJANAND_ASSETS is not set.');
        }
        if (HejanandReferenceInputs::missingCopy() !== []) {
            $this->markTestSkipped('The inputs are incomplete: ' . implode('; ', HejanandReferenceInputs::missingCopy()));
        }
        $in = HejanandReferenceInputs::all();
        $form = $this->fillTenant($in);
        $args = ['business' => $this->business->uid, '--assets' => $assets, '--inputs' => 'Hejanand'];

        // A dry run writes nothing.
        $this->artisan('website:seed-kaleb', $args)->assertSuccessful();
        $this->assertSame(0, \App\Models\QuestionnaireResponse::where('business_id', $this->business->id)->count());

        $this->artisan('website:seed-kaleb', $args + ['--apply' => true])->assertSuccessful();
        $this->post($this->url('generate'), ['answers_revision' => $this->wizardSession()->answers_revision])->assertRedirect();

        $website = Website::where('business_id', $this->business->id)->firstOrFail();
        $this->assertSame('photo_booth_reference_kaleb', $website->template_key);

        // The customer's colours survive Generate (it keeps the owner's theme tokens on top of the template's).
        $theme = (array) $website->theme;
        $this->assertSame('#e0107a', strtolower((string) $theme['brand_color']));
        $this->assertSame('#1b0a12', strtolower((string) $theme['dark_bg_color']));

        // One service page per experience, one page per event type, one area page. (Matched on slug or title: the generator names the addresses.)
        $pages = $website->pages()->get(['slug', 'title']);
        $has = fn (string $name) => $pages->contains(fn ($p) => str_contains((string) $p->slug, Str::slug($name)) || stripos((string) $p->title, $name) !== false);
        foreach (array_merge(array_column($in['booths'], 'name'), array_column($in['events'], 'name')) as $name) {
            $this->assertTrue($has($name), "a page exists for {$name}");
        }
        $this->assertTrue($has('Sacramento'), 'the Sacramento area page exists');
        $home = $website->pages()->where('is_home', true)->firstOrFail();
        $this->assertSame('hero', $home->sections[0]['type']);

        app(\App\Library\Website\WebsiteSearchVisibility::class)->release($website);
        app(\App\Library\Website\WebsitePublisher::class)->publish($website->fresh(), $this->platformAdminId());
        $website->refresh();

        // The "Check Availability" CTA opens the contact page, which embeds this business's own form.
        $deployment = \App\Models\FormDeployment::query()->where('form_id', $form->id)->firstOrFail();
        $homeHtml = $this->get(route('public.website.home', $website->public_id))->getContent();
        $this->assertStringContainsString('/sites/' . $website->public_id . '/photo-booth-contact', $homeHtml, 'the home CTA links to the contact page');
        $contact = $this->get(route('public.website.page', [$website->public_id, 'photo-booth-contact']));
        $contact->assertOk();
        $this->assertMatchesRegularExpression('#<iframe[^>]*src="[^"]*/forms/' . preg_quote((string) $deployment->uid, '#') . '"#', $contact->getContent());

        // No Kaleb copy anywhere, and the customer's gold (not the template's) is what the brand token resolves to.
        foreach ($website->publishedRevision->snapshot['pages'] as $page) {
            $isHome = ! empty($page['is_home']);
            $html = $this->get($isHome ? route('public.website.home', $website->public_id) : route('public.website.page', [$website->public_id, $page['slug']]))->getContent();
            foreach (KalebReferenceInputs::tokensOfTheFirstBusiness() as $token) {
                $this->assertStringNotContainsString($token, $html, 'Kaleb text on ' . ($page['slug'] ?? 'home'));
            }
            $this->assertStringNotContainsStringIgnoringCase('#fac815', $html, 'Kaleb gold on ' . ($page['slug'] ?? 'home'));
        }
        $this->assertStringContainsStringIgnoringCase('#e0107a', $homeHtml, 'the customer\'s gold reaches the rendered page');

        if (($dir = (string) getenv('HEJANAND_DUMP')) !== '') {
            $this->dump($website->fresh(), $dir);
        }
    }

    private function dump(Website $website, string $dir): void
    {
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
