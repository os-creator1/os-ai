<?php

namespace Tests\Feature\LocalSeo;

use App\Jobs\LocalSeo\PrepareAgencySeo;
use App\Library\LocalSeo\AgencyRankApproval;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\LocalSeo\AgencySeoRoutine;
use App\Library\Seo\Rank\SeoRankEntitlement;
use App\Library\Seo\Rank\SeoRankPlan;
use App\Library\Seo\Rank\SeoRankTrackingBudget;
use App\Models\SeoRankTarget;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

class AgencySeoRoutineTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    public function test_daily_fanout_isolated_by_active_link_and_never_spends(): void
    {
        $one = $this->createAgencyManagedClient();
        $two = $this->createAgencyManagedClient($one['agencyWorkspace'], 'Second', 'Second workspace');
        Queue::fake();
        Http::preventStrayRequests();
        app()->call([new PrepareAgencySeo(), 'handle']);
        Queue::assertPushed(PrepareAgencySeo::class, 2);
        foreach ([$two, $one] as $f) {
            app()->call([new PrepareAgencySeo($one['relationship']->id, $f['clientBusiness']->id), 'handle']);
        }
        $rows = collect(app(AgencySeoBoard::class)->rows($one['agencyWorkspace']))->keyBy('business.id');
        $this->assertNotNull($rows[$one['clientBusiness']->id]['routine']);
        $this->assertNull($rows[$two['clientBusiness']->id]['routine']);
        $this->assertDatabaseCount('seo_rank_targets', 0);
        $this->assertDatabaseCount('seo_keywords', 0);
    }

    public function test_built_pages_are_checked_without_claiming_live_status(): void
    {
        $result = AgencySeoRoutine::inspect(base_path('sites/djkue/site'), 'djkue');
        $this->assertMatchesRegularExpression('/[1-9][0-9]* built pages checked/', $result);
        $this->assertStringNotContainsString('published', $result);
    }

    public function test_paid_search_requires_current_exact_terms_and_link_and_is_idempotent(): void
    {
        $f = $this->createAgencyManagedClient();
        $business = $f['clientBusiness'];
        $agency = $f['agencyWorkspace'];
        $service = $business->services()->create(['name' => 'Wedding DJ', 'slug' => 'wedding-dj', 'kind' => 'service']);
        $business->locations()->create([
            'name' => 'Main', 'service_mode' => \App\Enums\Business\BusinessServiceMode::Storefront,
            'address_line_1' => '1 Main St', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1',
            'country_code' => 'CA', 'public_address' => true,
        ]);
        $provider = app(SeoRankTrackingBudget::class)->providerKey();
        DB::table('seo_rank_locations')->insert(['provider' => $provider, 'location_code' => 123456,
            'location_name' => 'Toronto,Ontario,Canada', 'country_iso' => 'CA', 'location_type' => 'City']);
        $plan = new SeoRankPlan('agency', false, 5, 7, 1000000, CarbonImmutable::now(), $agency->id);
        $this->mock(SeoRankEntitlement::class)->shouldReceive('planFor')->andReturn($plan);
        $budget = $this->mock(SeoRankTrackingBudget::class);
        $budget->shouldReceive('enabled', 'businessMaySpend')->andReturn(true);
        $budget->shouldReceive('isPausedBySpend')->andReturn(false);
        $budget->shouldReceive('depthFor')->andReturn(10);
        $budget->shouldReceive('estimateMicros')->andReturn(100);
        $budget->shouldReceive('providerKey')->andReturn($provider);
        $budget->shouldReceive('trackedTargetsQuery')->andReturn(SeoRankTarget::query());

        app(AgencySeoRoutine::class)->prepare($f['relationship'], $business);
        $proposal = app(AgencySeoBoard::class)->rows($agency)[0]['routine']['proposal'];
        $this->assertSame('Wedding DJ Toronto', $proposal['phrase']);
        $this->assertDatabaseCount('seo_rank_targets', 0);
        $this->authenticateAs($f['clientOwner']);
        $this->assertFalse(AgencyRankApproval::approve($agency, $business->uid, $proposal['hash']));
        $this->authenticateAs($f['agencyOwner']);
        $this->get(route('customer.workspaces.agency.seo.index', [$agency->uid]))
            ->assertOk()->assertSee('Wedding DJ Toronto')->assertSee('Start paid tracking');
        $service->update(['name' => 'Corporate DJ']);
        $this->assertFalse(AgencyRankApproval::approve($agency, $business->uid, $proposal['hash']));
        $service->update(['name' => 'Wedding DJ']);
        $this->post(route('customer.workspaces.agency.seo.approve', [$agency->uid]),
            ['plans' => [$business->uid.':'.$proposal['hash']]])->assertRedirect()->assertSessionHasNoErrors();
        $target = SeoRankTarget::sole();
        $this->assertTrue(AgencyRankApproval::covers($target, $business, $plan, $budget));
        $this->assertFalse(AgencyRankApproval::approve($agency, $business->uid, $proposal['hash']));
        $this->assertDatabaseCount('seo_keywords', 1);
        $this->assertDatabaseCount('seo_rank_targets', 1);
        $this->assertDatabaseCount('seo_rank_provider_ledger', 0);
        $higher = new SeoRankPlan('agency', false, 5, 7, 2000000, CarbonImmutable::now(), $agency->id);
        $this->assertFalse(AgencyRankApproval::covers($target, $business, $higher, $budget));
        DB::table('agency_client_workspace_relationships')->where('id', $f['relationship']->id)->delete();
        $this->assertFalse(AgencyRankApproval::covers($target, $business, $plan, $budget));
    }
}
