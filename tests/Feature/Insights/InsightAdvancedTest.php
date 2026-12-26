<?php

namespace Tests\Feature\Insights;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Jobs\Insights\GenerateInsightReports;
use App\Library\Insights\AgencyOverview;
use App\Library\Insights\InsightReportService;
use App\Library\Insights\PlatformInsights;
use App\Library\Insights\Revenue\RevenueOpportunities;
use App\Library\Insights\WebsiteProbe;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\BusinessInsightReport;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/** Regeneration, date ranges, the newer screens, briefing memory, agency health, platform report and scale. */
class InsightAdvancedTest extends TestCase
{
    use CreatesGrowthFixtures;
    use RefreshDatabase;
    use Concerns\CreatesInsightFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_insights.enabled' => true, 'opportunity.enabled' => true]);
        $this->setUpGrowthBusiness();
        $this->travelTo('2027-06-16 15:00:00');
        $this->business->forceFill(['timezone' => 'America/New_York'])->save();
    }

    private function actAsOwner(): void
    {
        $this->authenticateAs(Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail(), ['business_advisor', 'view_contact', 'payments_contracts', 'access_backend', 'chat_box']);
    }

    private function url(string $name, array $extra = []): string
    {
        return route('customer.workspaces.businesses.insights.' . $name, array_merge([$this->workspace->uid, $this->business->uid], $extra));
    }

    public function test_late_data_revises_a_stored_report_once_and_keeps_the_history(): void
    {
        $deal = $this->unansweredDeal(1, 50000, 'First');
        DB::table('crm_opportunities')->where('id', $deal->id)->update(['created_at' => '2027-06-15 14:00:00']);
        $reports = app(InsightReportService::class);
        $report = $reports->ensure($this->business, 'daily');
        $this->assertSame(1, $report->payload['current']['crm']['new_leads']);

        $late = $this->unansweredDeal(1, 50000, 'Imported later');
        DB::table('crm_opportunities')->where('id', $late->id)->update(['created_at' => '2027-06-15 16:00:00']);

        $this->travel(21)->hours();
        $this->assertSame(1, $reports->refreshRecent($this->business));
        $report->refresh();
        $this->assertSame(2, $report->payload['current']['crm']['new_leads']);
        $this->assertSame(2, (int) $report->version);
        $this->assertNotEmpty($report->revisions[0]['changed']);

        $this->travel(21)->hours();
        $reports->refreshRecent($this->business);
        $this->assertSame(2, (int) $report->refresh()->version, 'unchanged data is not a new version');
        $this->assertSame(1, BusinessInsightReport::query()->where('period', 'daily')->count());
    }

    public function test_custom_ranges_compare_with_the_previous_period_and_validate_input(): void
    {
        $this->actAsOwner();

        $data = $this->getJson($this->url('range') . '?from=2027-06-01&to=2027-06-15')->assertOk()->json();
        $this->assertSame(['from' => '2027-06-01', 'to' => '2027-06-15', 'timezone' => 'America/New_York'], $data['date_range']);
        $this->assertStringNotContainsString('year_ago', json_encode($data), 'nothing was recorded a year ago');

        foreach (['from=2027-06-15&to=2027-06-01', 'from=2020-01-01&to=2027-06-01', 'from=nonsense&to=2027-06-01'] as $query) {
            $this->getJson($this->url('range') . '?' . $query)->assertStatus(422);
        }
    }

    public function test_the_new_screens_render_and_are_not_open_to_other_accounts(): void
    {
        $this->actAsOwner();
        $this->document('signed', ['signed_at' => now()->subDays(20)], [[85000, -10]], 85000);
        $this->evaluateGrowth();

        $this->get($this->url('index'))->assertOk()->assertSee('Revenue needing attention')->assertSee('Not checked yet')->assertDontSee('data-bi-prepare');
        $revenue = $this->getJson($this->url('revenue'))->assertOk()->json();
        $this->assertSame(85000, $revenue['totals']['owed']['USD']);
        $this->assertSame(['chart', 'table'], array_column($revenue['blocks'], 'type'));
        $this->getJson($this->url('events'))->assertOk()->assertJsonStructure(['blocks']);
        $this->assertNotEmpty($this->getJson($this->url('coverage'))->assertOk()->json('areas'));

        [$stranger] = $this->crmTenant('Stranger Co', 'Stranger WS');
        $this->authenticateAs($stranger, ['business_advisor']);

        foreach (['revenue', 'events', 'coverage'] as $name) {
            $this->get($this->url($name))->assertNotFound();
        }
    }

    public function test_the_briefing_reports_changes_and_stops_repeating_minor_items(): void
    {
        $this->actAsOwner();
        $this->evaluateGrowth();

        $first = $this->getJson($this->url('briefing'))->assertOk()->json();
        $this->assertNull($first['changes'], 'nothing to compare with yet');
        $this->assertLessThanOrEqual(5, count($first['actions']));
        $minor = array_column(array_filter($first['actions'], fn ($a) => $a['severity'] === 'info'), 'type');

        for ($day = 1; $day <= 4; $day++) {
            $this->travel(1)->days();
            $this->evaluateGrowth();
            $later = $this->getJson($this->url('briefing'))->assertOk()->json();
        }

        $this->assertSame([], array_values(array_intersect($minor, array_column($later['actions'], 'type'))));

        $this->document('signed', ['signed_at' => now()->subDays(20)], [[85000, -10]], 85000);
        $this->travel(1)->days();
        $this->evaluateGrowth();
        $changed = $this->getJson($this->url('briefing'))->assertOk()->json();
        $this->assertNotEmpty($changed['changes']['new']);
        $this->assertSame($changed['changes'], $this->getJson($this->url('briefing'))->json('changes'), 'opening it twice a day does not erase the changes');
    }

    public function test_agency_health_pages_past_one_hundred_clients_with_a_flat_query_count(): void
    {
        [$agencyOwner, , $agency] = $this->tenant(WorkspacePlanTier::Agency, 'Agency Co', 'Agency WS');
        $count = function () use ($agency): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $data = app(AgencyOverview::class)->forAgency((int) $agency->id);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$data, $queries];
        };
        $link = function (int $n) use ($agencyOwner, $agency): void {
            [, , $client] = $this->tenant(WorkspacePlanTier::Growth, "Client {$n}", "Client WS {$n}");
            app(AgencyClientRelationshipManager::class)->create((int) $agencyOwner->user_id, $agency, $client);
        };

        for ($n = 1; $n <= 3; $n++) {
            $link($n);
        }
        [, $few] = $count();

        for ($n = 4; $n <= 105; $n++) {
            $link($n);
        }
        [$data, $many] = $count();

        $this->assertSame(105, $data['total']);
        $this->assertSame(5, $data['pages']);
        $this->assertCount(AgencyOverview::PAGE_SIZE, $data['clients']);
        $this->assertSame(105, $data['summary']['authorization']);
        // Entitlement checks are per visible client; everything else is grouped.
        $this->assertLessThanOrEqual($few + (AgencyOverview::PAGE_SIZE - 3) * 8, $many, "queries: {$few} for 3 clients, {$many} for 105");

        $last = app(AgencyOverview::class)->forAgency((int) $agency->id, null, '', 5);
        $this->assertCount(5, $last['clients']);
        $this->assertSame(1, app(AgencyOverview::class)->forAgency((int) $agency->id, null, 'Client 105')['matching']);
        $this->assertSame(0, app(AgencyOverview::class)->forAgency((int) $agency->id, 'integrations')['matching']);

        $this->authenticateAs($agencyOwner, ['business_advisor']);
        $this->get(route('customer.workspaces.agency-insights.index', $agency->uid) . '?page=2')->assertOk()->assertSee('does not predict', false)->assertSee('Page 2 of 5');
        $this->getJson(route('customer.workspaces.agency-insights.index', $agency->uid) . '?concern=churn')->assertStatus(422);
    }

    public function test_the_platform_report_is_for_the_platform_owner_and_holds_no_records(): void
    {
        $this->unansweredDeal(48, 70000, 'PrivateContactName');
        $this->evaluateGrowth();
        $service = app(PlatformInsights::class);

        $this->assertThrows(fn () => $service->report((int) $this->business->customer_id), AuthorizationException::class);

        $admin = User::create([
            'first_name' => 'Platform', 'last_name' => 'Admin', 'email' => 'platform-admin@example.test',
            'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);
        $report = $service->report((int) $admin->id);

        $this->assertSame(PlatformInsights::SCHEMA, $report['schema']);
        $this->assertGreaterThanOrEqual(1, $report['businesses']['active_30_days']);
        foreach (['onboarding', 'feature_adoption', 'trials', 'problems', 'setup_problems'] as $key) {
            $this->assertArrayHasKey($key, $report);
        }
        $this->assertNull($report['trials']['last_90_days']['percent']);
        $this->assertStringNotContainsString('PrivateContactName', json_encode($report));
        $this->assertStringNotContainsString($this->business->name, json_encode($report));
    }

    public function test_the_report_job_is_unique_per_business(): void
    {
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, new GenerateInsightReports(1));
        $this->assertSame('7', (new GenerateInsightReports(7))->uniqueId());
    }

    public function test_the_website_probe_only_contacts_public_addresses_and_counts_failures(): void
    {
        $websiteId = DB::table('websites')->insertGetId(['uid' => (string) Str::uuid(), 'public_id' => (string) Str::uuid(), 'business_id' => $this->business->id, 'status' => 'published', 'name' => 'Site', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['ok.example.com', 'internal.example.com'] as $domain) {
            DB::table('website_domains')->insert(['uid' => (string) Str::uuid(), 'website_id' => $websiteId, 'domain' => $domain, 'is_primary' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        Http::fake(['*' => Http::response('', 503)]);

        $probe = new WebsiteProbe(fn (string $host) => $host === 'internal.example.com' ? ['10.0.0.5'] : ['93.184.216.34']);
        $probe->run();
        $probe->run();

        $this->assertSame(2, (int) DB::table('business_website_checks')->where('domain', 'ok.example.com')->value('consecutive_failures'));
        $this->assertSame(0, DB::table('business_website_checks')->where('domain', 'internal.example.com')->count());
        Http::assertSentCount(2);
    }

    public function test_revenue_analysis_stays_within_its_query_budget_with_many_leads(): void
    {
        $service = app(RevenueOpportunities::class);
        $count = function () use ($service): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $service->analyse($this->business, ['crm', 'calendar', 'conversations', 'documents'], null, 5);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->unansweredDeal(48, 1000, 'Lead 0');
        $few = $count();

        for ($n = 1; $n <= 150; $n++) {
            $this->unansweredDeal(48, 1000, "Lead {$n}");
        }

        $this->assertSame($few, $count(), 'queries must not grow with the number of leads');
    }
}
