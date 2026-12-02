<?php

namespace Tests\Feature\Website\Setup;

use App\Library\Website\Design\ReferenceTemplateInstaller;
use App\Library\Website\WebsitePageStrategy;
use App\Models\QuestionnaireDefinition;
use App\Models\WebsiteTemplate;
use Database\Seeders\PhotoboothWebsiteSetupQuestionnaireSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Website\Concerns\CreatesWebsiteFixtures;
use Tests\Feature\Website\Concerns\DrivesGuidedWizard;
use Tests\TestCase;

/**
 * An environment that already has the Luxury Photo Booth template installed keeps that row's page manifest (the installer never rewrites an
 * existing row). The upgrade migration widens ONLY the manifest, so an owner-written legal page is planned and generated, while the row's
 * existing manifest entries, theme, name and activation state, and every pinned questionnaire response, stay exactly as they were.
 */
class InstalledReferenceManifestUpgradeTest extends TestCase
{
    use CreatesWebsiteFixtures;
    use DrivesGuidedWizard;
    use RefreshDatabase;

    private const KEY = 'photo_booth_reference_kaleb';

    public function test_the_migration_lets_a_legal_page_survive_planning_and_touches_nothing_else_on_the_row(): void
    {
        $this->seedGuidedWizard();
        app(ReferenceTemplateInstaller::class)->install();

        // The row as it was installed before this change: no legal page type and no Gallery/Backdrops sections on destination pages, an owner-edited
        // name and theme, switched off by the operator.
        $row = WebsiteTemplate::where('key', self::KEY)->firstOrFail();
        $old = (array) $row->page_manifest;
        $old['pages'] = array_values(array_map(function (array $page) {
            $page['allowed_section_types'] = array_values(array_diff($page['allowed_section_types'], ['gallery', 'backdrops']));

            return $page;
        }, array_filter($old['pages'], fn ($page) => $page['page_type'] !== 'legal')));
        $theme = ['primary_color' => '#123456'] + (array) $row->theme;
        $row->forceFill(['page_manifest' => $old, 'theme' => $theme, 'display_name' => 'Operator Luxury', 'is_active' => false])->save();
        $oldPageTypes = array_column($old['pages'], 'page_type');
        $this->assertNotContains('legal', $oldPageTypes);

        // An owner mid-setup, pinned to the published questionnaire version.
        $definition = QuestionnaireDefinition::where('key', PhotoboothWebsiteSetupQuestionnaireSeeder::KEY)->firstOrFail();
        // Production today: the published version predates the copy limits.
        $current = $definition->publishedVersion();
        $current->forceFill(['definition' => ['steps' => array_map(function (array $step) {
            unset($step['max_length']);

            return $step;
        }, $current->storedSteps())]])->save();
        $pinnedVersionId = $current->id;
        $this->tenant(['name' => 'Glow Booths'], ['city' => 'Spokane', 'region' => 'WA']);
        $this->continueStep('base_location', ['value' => ['city' => 'Spokane', 'region' => 'WA', 'country_code' => 'US']])->assertOk();
        $session = $this->wizardSession();
        $this->assertSame($pinnedVersionId, $session->questionnaire_version_id);
        $answersBefore = $session->answers;

        $owner = ['legal' => ['privacy' => ['title' => 'Privacy Policy', 'body' => 'We keep it simple.']]];
        $plan = fn () => collect(app(WebsitePageStrategy::class)->withOwnerPages($owner)->planWithExplanation($this->business, WebsiteTemplate::where('key', self::KEY)->firstOrFail(), \App\Models\Website::where('business_id', $this->business->id)->first() ?? $this->createWebsite($this->business))['plan'])->pluck('page_type')->all();

        $this->assertNotContains('legal', $plan(), 'Before the migration the saved legal document is silently left out.');

        (include database_path('migrations/2026_12_28_110000_upgrade_reference_template_page_manifests.php'))->up();

        $this->assertContains('legal', $plan(), 'After the migration the legal page is planned.');

        $after = WebsiteTemplate::where('key', self::KEY)->firstOrFail();
        // Existing manifest entries survive: every page type is still there, and each allowed section list only grew.
        $afterByType = collect($after->page_manifest['pages'])->keyBy('page_type');
        foreach ($old['pages'] as $page) {
            $kept = $afterByType->get($page['page_type']);
            $this->assertNotNull($kept, "{$page['page_type']} is still in the manifest");
            $this->assertSame([], array_diff($page['allowed_section_types'], $kept['allowed_section_types']), "{$page['page_type']} lost no allowed section type");
        }
        // Nothing else on the row moved.
        $this->assertSame($theme, $after->theme);
        $this->assertSame('Operator Luxury', $after->display_name);
        $this->assertFalse((bool) $after->is_active);

        // Running it again changes nothing; a row that already has the legal page type is left alone.
        $manifest = $after->page_manifest;
        (include database_path('migrations/2026_12_28_110000_upgrade_reference_template_page_manifests.php'))->up();
        $this->assertSame($manifest, WebsiteTemplate::where('key', self::KEY)->firstOrFail()->page_manifest);

        // The questionnaire republish that ships with the same release: pinned responses stay on their version and keep their answers.
        (include database_path('migrations/2026_12_28_100000_publish_photobooth_setup_questionnaire_page_text_limits.php'))->up();
        $published = $definition->fresh()->publishedVersion();
        $this->assertGreaterThan($pinnedVersionId, $published->id, 'a new version was published');
        $this->assertSame(240, collect($published->steps())->firstWhere('key', 'gallery_page_text')['max_length'], 'the new version carries the limits');
        $this->assertArrayNotHasKey('max_length', collect($current->fresh()->steps())->firstWhere('key', 'gallery_page_text'), 'the pinned version is unchanged');
        $this->assertSame($pinnedVersionId, $this->wizardSession()->questionnaire_version_id, 'the in-progress response stays pinned to its original version');
        $this->assertSame($answersBefore, $this->wizardSession()->answers);
    }
}
