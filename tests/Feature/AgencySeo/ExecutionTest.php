<?php

namespace Tests\Feature\AgencySeo;

use App\Enums\Business\BusinessServiceMode;
use App\Library\AgencySeo\AgencyRankApproval;
use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\ClientRefresher;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Geo\GeoRankProvider;
use App\Library\AgencySeo\GeoScanner;
use App\Library\AgencySeo\StaticSeoPatch;
use App\Library\AgencySeo\TaskRunner;
use App\Library\AgencySeo\TaskStatus;
use App\Library\Seo\Rank\Provider\FakeSeoRankProvider;
use App\Library\Seo\Rank\Provider\SeoRankProvider;
use App\Library\Seo\Rank\SeoRankEntitlement;
use App\Library\Seo\Rank\SeoRankPlan;
use App\Library\Seo\Rank\SeoRankTrackingBudget;
use App\Library\Website\WebsitePublisher;
use App\Models\AgencySeoGeoScan;
use App\Models\AgencySeoSetting;
use App\Models\AgencySeoTask;
use App\Models\BusinessLocation;
use App\Models\SeoRankTarget;
use App\Models\Website;
use App\Models\WebsiteRevision;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** What an approval actually does: website publish and rollback, paid tracking, paid grid scans, static patches. */
class ExecutionTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->ctx = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $business = $this->ctx['clientBusiness'];
        $business->services()->create(['name' => 'Photo Booth Rental', 'slug' => 'photo-booth-rental', 'kind' => 'service']);
        BusinessLocation::create([
            'business_id' => $business->id, 'name' => 'Main', 'service_mode' => BusinessServiceMode::Storefront,
            'address_line_1' => '1 Main St', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1', 'country_code' => 'CA',
            'public_address' => true, 'is_primary' => true, 'latitude' => 43.65, 'longitude' => -79.38,
        ]);
    }

    private function refresh(): void
    {
        app(ClientRefresher::class)->refresh($this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness']->fresh());
    }

    private function approve(AgencySeoTask $task): AgencySeoTask
    {
        app(Approvals::class)->approve($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $task->uid, $task->token());

        return $task->fresh();
    }

    private function publishedSite(): Website
    {
        $website = Website::create(['business_id' => $this->ctx['clientBusiness']->id, 'name' => 'Snap Booth Co', 'status' => \App\Enums\Website\WebsiteStatus::Draft]);
        app(\App\Library\Website\WebsiteDraftPageService::class)->createPage($website, ['title' => 'Home', 'is_home' => true, 'sections' => []]);
        app(WebsitePublisher::class)->publish($website, $this->ctx['clientOwner']->user->id);

        return $website->fresh();
    }

    private function live(Website $website): array
    {
        return WebsiteRevision::query()->findOrFail($website->fresh()->published_revision_id)->snapshot['pages'][0]['seo'];
    }

    public function test_an_approved_search_title_is_published_and_can_be_rolled_back(): void
    {
        $website = $this->publishedSite();
        $this->refresh();
        $task = AgencySeoTask::query()->where('rule_id', 'WEB-TITLE')->firstOrFail();
        $before = $this->live($website)['seo_title'];

        $task = $this->approve($task);

        $this->assertSame(TaskStatus::Completed, $task->status, (string) $task->failure_reason);
        $this->assertSame($task->proposed_value['v'], $this->live($website)['seo_title']);

        app(Approvals::class)->rollback($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $task->uid);
        $this->assertSame($before, $this->live($website)['seo_title']);
        $this->assertSame($before, $website->pages()->first()->seo_title);
    }

    public function test_a_draft_with_other_edits_is_never_published_on_the_clients_behalf(): void
    {
        $website = $this->publishedSite();
        $this->refresh();
        $task = AgencySeoTask::query()->where('rule_id', 'WEB-TITLE')->firstOrFail();
        $website->pages()->first()->update(['title' => 'Half-finished client edit']);
        $live = $this->live($website);

        $task = $this->approve($task);

        $this->assertNotSame(TaskStatus::Completed, $task->status);
        $this->assertSame($live, $this->live($website));
    }

    public function test_paid_tracking_starts_only_on_the_owners_approval_and_stops_on_unlink(): void
    {
        FakeSeoRankProvider::reset();
        $this->app->singleton(SeoRankProvider::class, fn () => new FakeSeoRankProvider());
        config(['seo.rank_tracking.enabled' => true]);
        $agency = $this->ctx['agencyWorkspace'];
        DB::table('seo_rank_locations')->insert(['provider' => app(SeoRankTrackingBudget::class)->providerKey(), 'location_code' => 123456,
            'location_name' => 'Toronto,Ontario,Canada', 'country_iso' => 'CA', 'location_type' => 'City']);
        $this->mock(SeoRankEntitlement::class)->shouldReceive('planFor')
            ->andReturn(new SeoRankPlan('agency', false, 20, 7, 20_000_000, CarbonImmutable::now()->startOfMonth(), $agency->id));

        $this->refresh();
        $task = AgencySeoTask::query()->where('action_type', 'rank_package')->firstOrFail();
        $this->assertSame(TaskStatus::AwaitingApproval, $task->status, implode(' ', (array) $task->evidence));
        $this->assertGreaterThan(0, $task->cost_micros);
        $this->assertSame(0, SeoRankTarget::query()->count());

        $task = $this->approve($task);

        $this->assertSame(TaskStatus::Completed, $task->status, (string) $task->failure_reason);
        $count = SeoRankTarget::query()->where('tracking_state', 'tracking')->count();
        $this->assertSame(count($task->payload['phrases']), $count);
        app(TaskRunner::class)->run($task->id);
        $this->assertSame($count, SeoRankTarget::query()->count());

        app(\App\Library\Workspace\AgencyClientRelationshipManager::class)
            ->terminate((int) $this->ctx['agencyOwner']->user_id, $this->ctx['relationship'], 'Ended');
        $this->assertSame(0, SeoRankTarget::query()->where('tracking_state', 'tracking')->count());
    }

    private function geoProvider(): object
    {
        $provider = new class implements GeoRankProvider
        {
            public int $calls = 0;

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
                $this->calls++;

                return array_map(fn (int $i): ?array => $i === 0 ? null : [
                    ['position' => 1, 'name' => 'City Snap', 'domain' => 'citysnap.example'],
                    ['position' => 4, 'name' => 'Snap Booth Co', 'domain' => null],
                ], array_keys($points));
            }
        };
        $this->app->instance(GeoRankProvider::class, $provider);
        config(['agency_seo.geo_grid.enabled' => true]);

        return $provider;
    }

    private function scanTask(): AgencySeoTask
    {
        return app(GeoScanner::class)->request($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(),
            $this->ctx['clientBusiness']->fresh(), 'photo booth rental', 3, 5);
    }

    public function test_one_approval_buys_one_grid_scan_and_an_unread_point_is_not_billed(): void
    {
        $provider = $this->geoProvider();
        $task = $this->scanTask();
        $this->assertSame(0, $provider->calls);
        $this->assertSame(9 * 2000, $task->cost_micros);

        $task = $this->approve($task);
        app(TaskRunner::class)->run($task->id);

        $this->assertSame(TaskStatus::Completed, $task->status, (string) $task->failure_reason);
        $this->assertSame(1, $provider->calls);
        $scan = AgencySeoGeoScan::query()->sole();
        $this->assertSame(8 * 2000, (int) $scan->actual_micros);
        $summary = GeoScanner::summary($scan->points);
        $this->assertSame([9, 8, 0, 100], [$summary['points'], $summary['measured'], $summary['top3'], $summary['top10']]);
    }

    public function test_the_agency_cap_refuses_the_purchase(): void
    {
        $provider = $this->geoProvider();
        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->ctx['agencyWorkspace']->id, 'monthly_cap_micros' => 1000]);
        $task = $this->scanTask();

        try {
            $this->approve($task);
            $this->fail('Approved over the cap.');
        } catch (ExecutionRefused) {
        }
        $this->assertSame(0, $provider->calls);
        $this->assertSame(0, AgencySeoGeoScan::query()->count());
    }

    public function test_a_static_site_patch_keeps_existing_overrides_and_never_writes_into_the_site(): void
    {
        $file = base_path('sites/djkue/'.StaticSeoPatch::FILE);
        $existed = is_file($file);
        $task = new AgencySeoTask(['payload' => ['site' => 'djkue', 'slug' => 'home', 'field' => 'title'], 'proposed_value' => ['v' => 'DJ in Tampa | DJ Kue']]);

        $this->assertTrue(app(StaticSeoPatch::class)->supported('djkue'));
        $json = json_decode(app(StaticSeoPatch::class)->contents('djkue', [$task]), true);

        $this->assertSame('DJ in Tampa | DJ Kue', $json['home']['title']);
        $this->assertSame($existed, is_file($file));
        $this->assertFalse(app(StaticSeoPatch::class)->live($task));
    }

    public function test_the_overview_query_count_does_not_explode_with_more_clients(): void
    {
        $this->authenticateAs($this->ctx['agencyOwner']);
        $url = route('customer.workspaces.agency.seo.index', [$this->ctx['agencyWorkspace']->uid]);
        $count = function () use ($url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();

            return count(DB::getQueryLog());
        };
        $this->refresh();
        $one = $count();
        foreach (['B', 'C', 'D', 'E'] as $name) {
            $this->createAgencyManagedClient($this->ctx['agencyWorkspace'], 'Client '.$name, 'WS '.$name);
        }
        $five = $count();

        $this->assertLessThanOrEqual(10, ($five - $one) / 4, "1 client: $one queries, 5 clients: $five queries");
    }
}
