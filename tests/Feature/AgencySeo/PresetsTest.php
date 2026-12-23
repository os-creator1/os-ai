<?php

namespace Tests\Feature\AgencySeo;

use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\GeoScanner;
use App\Library\AgencySeo\GeoSchedule;
use App\Library\AgencySeo\Geo\GeoRankProvider;
use App\Library\AgencySeo\Presets;
use App\Library\AgencySeo\Research\KeywordDataProvider;
use App\Library\AgencySeo\SpendGate;
use App\Library\Seo\Rank\Provider\FakeSeoRankProvider;
use App\Library\Seo\Rank\Provider\SeoRankProvider;
use App\Library\Seo\Rank\SeoRankEntitlement;
use App\Library\Seo\Rank\SeoRankPlan;
use App\Library\Seo\Rank\SeoRankTrackingBudget;
use App\Models\AgencySeoAuthorization;
use App\Models\AgencySeoClientSetting;
use App\Models\AgencySeoCompetitor;
use App\Models\SeoRankTarget;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\AgencySeo\Concerns\AgencySeoScenario;
use Tests\Feature\AgencySeo\Concerns\FakeKeywordData;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Agency presets (estimate, one approval, automatic setup of new links) and the competitor comparison. */
class PresetsTest extends TestCase
{
    use AgencySeoScenario;
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/Concerns/FakeProviders.php';
        $this->setUpScenario();
        Mail::fake();
        FakeSeoRankProvider::reset();
        $this->app->singleton(SeoRankProvider::class, fn () => new FakeSeoRankProvider());
        $this->app->instance(KeywordDataProvider::class, new FakeKeywordData);
        config(['seo.rank_tracking.enabled' => true, 'agency_seo.geo_grid.enabled' => true, 'agency_seo.research.enabled' => true]);
        DB::table('seo_rank_locations')->insert(['provider' => app(SeoRankTrackingBudget::class)->providerKey(), 'location_code' => 123456,
            'location_name' => 'Toronto,Ontario,Canada', 'country_iso' => 'CA', 'location_type' => 'City']);
        $this->app->instance(GeoRankProvider::class, $this->maps());
        $agencyId = $this->ctx['agencyWorkspace']->id;
        $this->mock(SeoRankEntitlement::class)->shouldReceive('planFor')
            ->andReturn(new SeoRankPlan('agency', false, 20, 7, 20_000_000, CarbonImmutable::now()->startOfMonth(), $agencyId));
    }

    private function maps(): GeoRankProvider
    {
        return new class implements GeoRankProvider
        {
            public function key(): string
            {
                return 'fake';
            }

            public function configured(): bool
            {
                return true;
            }

            public function search(string $keyword, array $points): array
            {
                return array_map(fn (array $p) => [
                    ['name' => 'Rival Booths', 'domain' => 'rival.test', 'position' => 1, 'category' => 'Photo booth rental service',
                        'additional' => ['Wedding service'], 'rating' => 4.9, 'reviews' => 210],
                    ['name' => 'Snap Booth Co', 'domain' => null, 'position' => 2, 'category' => 'Photo booth rental service',
                        'additional' => [], 'rating' => 4.7, 'reviews' => 40],
                ], $points);
            }
        };
    }

    private function owner()
    {
        return $this->ctx['agencyOwner']->user;
    }

    private function agency()
    {
        return $this->ctx['agencyWorkspace']->fresh();
    }

    private function business()
    {
        return $this->ctx['clientBusiness']->fresh();
    }

    private function auth(string $kind): ?AgencySeoAuthorization
    {
        return app(SpendGate::class)->active((int) $this->agency()->id, (int) $this->business()->id, $kind);
    }

    public function test_the_estimate_uses_list_prices_for_each_preset(): void
    {
        $presets = app(Presets::class);
        $standard = $presets->estimate('standard', false);
        // 5 searches x 7,200 x 5 weekly checks; 2 monthly 5x5 grids at 2,000 a point.
        $this->assertSame(180_000, $standard['rank']);
        $this->assertSame(100_000, $standard['grids']);
        $this->assertSame(720_000, $presets->estimate('growth', false)['rank']);
        // 5 weekly 7x7 grids: 5 x 49 x 2,000 x 4.35.
        $this->assertSame(2_131_500, $presets->estimate('intensive', false)['grids']);
        $this->assertSame($standard['total'] + 180_000, $presets->estimate('standard', true)['total']);
    }

    public function test_one_approval_sets_up_tracking_grids_research_and_reports_and_removal_stops_it(): void
    {
        config(['agency_seo.report_email.enabled' => true]);
        $this->business()->forceFill(['email' => 'client@example.test'])->save();

        app(Presets::class)->assign($this->owner(), $this->agency(), [$this->business()], 'standard', false, true);

        $client = AgencySeoClientSetting::query()->where('business_id', $this->business()->id)->firstOrFail();
        $this->assertSame('standard', $client->preset);
        $this->assertSame(7, $client->rank_cadence_days);
        $this->assertNull($client->preset_pending, json_encode($client->preset_pending));
        $this->assertGreaterThan(app(Presets::class)->estimate('standard', false)['total'], $client->monthly_cap_micros);
        $this->assertNotNull($this->auth(SpendGate::KEYWORD_RESEARCH));
        $this->assertSame(['keywords' => 2, 'size' => 5, 'frequency' => 'monthly'], [
            'keywords' => count($this->auth(SpendGate::GEO_SCHEDULE)->terms['keywords']),
            'size' => $this->auth(SpendGate::GEO_SCHEDULE)->terms['size'], 'frequency' => $this->auth(SpendGate::GEO_SCHEDULE)->terms['frequency']]);
        $this->assertSame(['client@example.test'], $this->auth(SpendGate::REPORT_EMAIL)->terms['recipients']);
        $this->assertNull($this->auth(SpendGate::AI_CONTENT), 'AI was not chosen.');
        $tracked = SeoRankTarget::query()->where('tracking_state', 'tracking')->count();
        $this->assertGreaterThan(0, $tracked);
        $this->assertLessThanOrEqual(5, $tracked);

        $this->authenticateAs($this->ctx['agencyOwner']);
        $this->post(route('customer.workspaces.agency.seo.client.settings', [$this->agency()->uid, $this->business()->uid]), ['rank_cadence_days' => 30])->assertRedirect();
        $this->assertSame(30, $client->fresh()->rank_cadence_days);
        $this->assertSame(30, SeoRankTarget::query()->where('tracking_state', 'tracking')->firstOrFail()->agency_approval['days']);

        app(Presets::class)->remove($this->owner(), $this->agency(), $this->business());

        foreach ([SpendGate::KEYWORD_RESEARCH, SpendGate::GEO_SCHEDULE, SpendGate::REPORT_EMAIL] as $kind) {
            $this->assertNull($this->auth($kind), $kind);
        }
        $this->assertSame(0, SeoRankTarget::query()->where('tracking_state', 'tracking')->count());
    }

    public function test_a_preset_cannot_pass_the_limit_and_only_the_owner_may_activate(): void
    {
        DB::table('agency_seo_settings')->insert(['agency_workspace_id' => $this->agency()->id, 'monthly_cap_micros' => 100_000,
            'alert_threshold_percent' => 80, 'report_delivery' => 'manual', 'automation_enabled' => true, 'auto_onboard' => true]);
        foreach ([[$this->owner(), 'limit'], [$this->ctx['clientOwner']->user, 'owner']] as [$actor, $word]) {
            try {
                app(Presets::class)->assign($actor, $this->agency(), [$this->business()], 'standard', false, false);
                $this->fail('Should have been refused.');
            } catch (ExecutionRefused $e) {
                $this->assertStringContainsString($word, $e->getMessage());
            }
        }
        $this->assertSame(0, AgencySeoAuthorization::query()->count());
    }

    public function test_a_newly_linked_client_gets_the_approved_preset_only_within_the_approved_amounts(): void
    {
        DB::table('agency_seo_settings')->insert(['agency_workspace_id' => $this->agency()->id, 'alert_threshold_percent' => 80,
            'report_delivery' => 'manual', 'automation_enabled' => true, 'auto_onboard' => true,
            'preset_policy' => json_encode($policy = ['preset' => 'standard', 'ai' => false, 'email' => false, 'max_client_micros' => 100_000,
                'max_agency_micros' => 10_000_000, 'approved_by' => $this->owner()->id, 'approved_at' => now()->subDay()->toDateTimeString()])]);

        $this->refresh();
        $client = AgencySeoClientSetting::query()->where('business_id', $this->business()->id)->firstOrFail();
        $this->assertNull($client->preset);
        $this->assertStringContainsString('per-client maximum', $client->preset_pending['Automatic setup']);
        $this->assertSame(0, AgencySeoAuthorization::query()->count());

        DB::table('agency_seo_settings')->update(['preset_policy' => json_encode(['max_client_micros' => 2_000_000] + $policy)]);
        $this->refresh();
        $this->assertSame('standard', $client->fresh()->preset);
        $this->assertNotNull($this->auth(SpendGate::GEO_SCHEDULE));

        // Stopped by hand stays stopped, even though the preset is retried.
        $this->authenticateAs($this->ctx['agencyOwner']);
        $this->post(route('customer.workspaces.agency.seo.client.revoke', [$this->agency()->uid, $this->business()->uid, SpendGate::GEO_SCHEDULE]))->assertRedirect();
        app(Presets::class)->apply($this->agency(), $this->business());
        $this->assertNull($this->auth(SpendGate::GEO_SCHEDULE));
    }

    public function test_the_screen_previews_the_total_and_activation_must_match_it(): void
    {
        $this->authenticateAs($this->ctx['agencyOwner']);
        $uid = $this->agency()->uid;
        $query = ['preset' => 'standard', 'clients' => [$this->business()->uid]];
        $total = app(Presets::class)->estimate('standard', false)['total'];

        $this->get(route('customer.workspaces.agency.seo.presets', [$uid]))->assertOk()->assertSee('Intensive');
        $this->get(route('customer.workspaces.agency.seo.presets', [$uid] + $query))->assertOk()->assertSee('Estimated agency total');
        $this->post(route('customer.workspaces.agency.seo.presets.activate', [$uid]), $query + ['expected_total' => $total - 1, 'confirm' => 1])
            ->assertSessionHas('status', 'error');
        $this->assertSame(0, AgencySeoAuthorization::query()->count());
        $this->post(route('customer.workspaces.agency.seo.presets.activate', [$uid]), $query + ['expected_total' => $total, 'confirm' => 1])
            ->assertSessionHas('status', 'success');
        $this->assertNotNull($this->auth(SpendGate::GEO_SCHEDULE));
    }

    public function test_scans_record_categories_and_reviews_for_the_comparison(): void
    {
        app(GeoSchedule::class)->authorize($this->owner(), $this->agency(), $this->business(), ['photo booth toronto'], 3, 5, 'monthly');
        $this->assertSame(1, app(GeoSchedule::class)->runDue());

        $rival = AgencySeoCompetitor::query()->where('name', 'Rival Booths')->firstOrFail();
        $this->assertSame(210, $rival->metrics['maps']['reviews']);
        $own = AgencySeoClientSetting::query()->where('business_id', $this->business()->id)->firstOrFail()->own_profile;
        $this->assertSame(40, $own['reviews']);

        $this->refresh();
        $this->authenticateAs($this->ctx['agencyOwner']);
        $this->get(route('customer.workspaces.agency.seo.client', [$this->agency()->uid, $this->business()->uid, 'tab' => 'competitors']))
            ->assertOk()->assertSee('170 more reviews')->assertSee('Wedding service');
    }

    public function test_platform_data_ceilings_cover_map_grids(): void
    {
        config(['seo.rank_tracking.global_monthly_cap_micros' => 1]);
        app(GeoSchedule::class)->authorize($this->owner(), $this->agency(), $this->business(), ['photo booth toronto'], 3, 5, 'monthly');
        $this->assertSame(0, app(GeoSchedule::class)->runDue());
        $this->assertStringContainsString('platform monthly data limit', $this->auth(SpendGate::GEO_SCHEDULE)->last_error);
        $this->assertTrue($this->auth(SpendGate::GEO_SCHEDULE)->next_run_at->lte(now()->addDay()), 'A refused scan is retried soon, not next month.');
    }

    public function test_unlinking_revokes_the_approvals_and_leaves_the_committed_total(): void
    {
        app(Presets::class)->assign($this->owner(), $this->agency(), [$this->business()], 'standard', false, false);
        $this->assertGreaterThan(0, app(Presets::class)->committed((int) $this->agency()->id));

        app(\App\Library\Workspace\AgencyClientRelationshipManager::class)
            ->terminate((int) $this->owner()->id, $this->ctx['relationship'], 'Ended');

        $this->assertSame(0, AgencySeoAuthorization::query()->whereNull('revoked_at')->count());
        $this->assertNull(AgencySeoClientSetting::query()->where('business_id', $this->business()->id)->value('preset'));
        $this->assertSame(0, app(Presets::class)->committed((int) $this->agency()->id));
    }

    public function test_the_committed_total_follows_the_check_frequency_and_the_platform_wide_ceiling(): void
    {
        $presets = app(Presets::class);
        $presets->assign($this->owner(), $this->agency(), [$this->business()], 'standard', false, false);
        $weekly = $presets->committed((int) $this->agency()->id);

        $this->authenticateAs($this->ctx['agencyOwner']);
        $cap = AgencySeoClientSetting::query()->where('business_id', $this->business()->id)->value('monthly_cap_micros');
        $this->post(route('customer.workspaces.agency.seo.client.settings', [$this->agency()->uid, $this->business()->uid]),
            ['rank_cadence_days' => 1, 'monthly_cap' => $cap / 1_000_000])->assertSessionHas('message', fn ($m) => str_contains($m, 'above its cap'));
        // Daily is 30 checks a month instead of 5: 25 more of 5 searches at 7,200.
        $this->assertSame($weekly + 25 * 5 * 7_200, $presets->committed((int) $this->agency()->id));

        config(['seo.rank_tracking.global_monthly_cap_micros' => 1_000_000]);
        $this->assertSame(1_000_000, $presets->limit((int) $this->agency()->id));
    }
}
