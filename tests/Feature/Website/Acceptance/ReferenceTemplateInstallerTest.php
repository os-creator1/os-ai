<?php

namespace Tests\Feature\Website\Acceptance;

use App\Library\Website\Design\ReferenceTemplateInstaller;
use App\Models\WebsiteTemplate;
use Database\Seeders\WebsiteTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The additive, reference-only template installation path (`website:install-reference-templates`): it creates only the three
 * reference rows, is idempotent, and never modifies any other row nor an existing reference row.
 * Isolated test database only; no customer data.
 */
final class ReferenceTemplateInstallerTest extends TestCase
{
    use RefreshDatabase;

    private const REFERENCE = ['photo_booth_reference_kaleb', 'photo_booth_reference_booths', 'photo_booth_reference_greenbelt'];

    /** Existing production-like rows: the five established Photo Booth designs (incl. Emerald Gold), Dog Boarding and Tutoring — with operator edits. */
    private function installExistingRows(): void
    {
        WebsiteTemplate::query()->delete();

        $established = array_values(array_filter(WebsiteTemplateSeeder::templates(), fn (array $t) => ! in_array($t['key'], self::REFERENCE, true)));
        $this->assertCount(5, $established, 'five established Photo Booth designs');
        $this->assertContains('photo_booth_emerald', array_column($established, 'key'));

        foreach (array_merge($established, WebsiteTemplateSeeder::nicheTemplates()) as $definition) {
            WebsiteTemplate::create($definition);
        }

        // An operator customised two existing rows after seeding: a re-seed would silently overwrite these.
        WebsiteTemplate::where('key', 'photo_booth_modern')->update(['display_name' => 'Operator renamed design', 'description' => 'Operator edit']);
        $emerald = WebsiteTemplate::where('key', 'photo_booth_emerald')->firstOrFail();
        $emerald->theme = array_merge($emerald->theme, ['primary_color' => '#112233']);
        $emerald->save();
    }

    /** @return array<string, array<string, mixed>> every row, keyed by template key, with all columns */
    private function snapshot(): array
    {
        return WebsiteTemplate::query()->orderBy('key')->get()->mapWithKeys(fn (WebsiteTemplate $t) => [$t->key => $t->getAttributes()])->all();
    }

    public function test_it_creates_exactly_the_three_missing_reference_templates_and_changes_nothing_else(): void
    {
        $this->installExistingRows();
        $before = $this->snapshot();
        $this->assertCount(0, array_intersect(array_keys($before), self::REFERENCE));

        $report = app(ReferenceTemplateInstaller::class)->install();

        $this->assertEqualsCanonicalizing(self::REFERENCE, $report['created']);
        $after = $this->snapshot();
        $this->assertCount(count($before) + 3, $after);

        foreach ($before as $key => $row) {
            $this->assertSame($row, $after[$key], "existing template {$key} must be byte-for-byte unchanged (canonical, Emerald Gold, Dog Boarding, Tutoring)");
        }
        $this->assertSame('Operator renamed design', $after['photo_booth_modern']['display_name']);

        // The created rows ARE the shipped definitions (single source), active and usable.
        foreach (WebsiteTemplateSeeder::referenceTemplates() as $definition) {
            $row = WebsiteTemplate::where('key', $definition['key'])->firstOrFail();
            $this->assertTrue($row->is_active);
            $this->assertSame('photo_booth_service', $row->niche_key);
            $this->assertEquals($definition['theme'], $row->theme);   // MySQL JSON does not preserve key order
            $this->assertSame($definition['display_name'], $row->display_name);
        }
    }

    public function test_it_is_idempotent(): void
    {
        $this->installExistingRows();
        app(ReferenceTemplateInstaller::class)->install();
        $afterFirst = $this->snapshot();

        $second = app(ReferenceTemplateInstaller::class)->install();

        $this->assertSame([], $second['created']);
        $this->assertEqualsCanonicalizing(self::REFERENCE, $second['present']);
        $this->assertSame([], $second['differs']);
        $this->assertSame([], $second['incompatible']);
        $this->assertSame($afterFirst, $this->snapshot());
    }

    public function test_an_existing_reference_row_is_preserved_and_incompatible_configuration_is_reported_not_overwritten(): void
    {
        $this->installExistingRows();
        // The operator already has the Booths row with a custom name, and the Greenbelt row broken (wrong header, inactive).
        $definitions = collect(WebsiteTemplateSeeder::referenceTemplates())->keyBy('key');
        WebsiteTemplate::create(array_merge($definitions['photo_booth_reference_booths'], ['display_name' => 'Our Booths look']));
        $broken = $definitions['photo_booth_reference_greenbelt'];
        $broken['theme']['header_variant'] = 'default';
        $broken['is_active'] = false;
        WebsiteTemplate::create($broken);
        $before = $this->snapshot();

        $report = app(ReferenceTemplateInstaller::class)->install();

        $this->assertSame(['photo_booth_reference_kaleb'], $report['created']);
        $this->assertSame(['display_name'], $report['differs']['photo_booth_reference_booths']);
        $this->assertArrayNotHasKey('photo_booth_reference_booths', $report['incompatible'], 'a renamed row is informational, not incompatible');
        $this->assertEqualsCanonicalizing(['theme.header_variant', 'is_active'], $report['incompatible']['photo_booth_reference_greenbelt']);

        $after = $this->snapshot();
        foreach ($before as $key => $row) {
            $this->assertSame($row, $after[$key], "{$key} untouched");
        }
        $this->assertSame('Our Booths look', $after['photo_booth_reference_booths']['display_name']);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->installExistingRows();
        $before = $this->snapshot();

        $report = app(ReferenceTemplateInstaller::class)->install(true);

        $this->assertEqualsCanonicalizing(self::REFERENCE, $report['created'], 'reported as would-create');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_artisan_command_installs_succeeds_on_rerun_and_fails_on_incompatible_rows_without_writing(): void
    {
        $this->installExistingRows();

        $this->artisan('website:install-reference-templates')->expectsOutputToContain('Created: photo_booth_reference_kaleb')->assertExitCode(0);
        $this->assertSame(3, WebsiteTemplate::whereIn('key', self::REFERENCE)->count());

        $this->artisan('website:install-reference-templates')->expectsOutputToContain('Nothing to install')->assertExitCode(0);

        WebsiteTemplate::where('key', 'photo_booth_reference_kaleb')->update(['is_active' => false]);
        $before = $this->snapshot();
        $this->artisan('website:install-reference-templates')->expectsOutputToContain('incompatible configuration')->assertExitCode(1);
        $this->assertSame($before, $this->snapshot());
    }
}
