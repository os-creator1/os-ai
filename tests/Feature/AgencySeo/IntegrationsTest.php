<?php

namespace Tests\Feature\AgencySeo;

use App\Library\Ai\AiCompletionResult;
use App\Library\Ai\Contracts\AiCompletionClient;
use App\Library\Ai\Providers\FakeAiCompletionClient;
use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\GbpProfileClient;
use App\Library\AgencySeo\Geo\GeoRankProvider;
use App\Library\AgencySeo\GeoSchedule;
use App\Library\AgencySeo\GeoTrends;
use App\Library\AgencySeo\Google\GoogleSeoClient;
use App\Library\AgencySeo\Google\GoogleSeoSync;
use App\Library\AgencySeo\MonthlyReports;
use App\Library\AgencySeo\ReportDelivery;
use App\Library\AgencySeo\ReportPdf;
use App\Library\AgencySeo\Research\KeywordDataProvider;
use App\Library\AgencySeo\Research\KeywordResearchRunner;
use App\Library\AgencySeo\SpendGate;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpPublishing\Contracts\GbpPublishingClient;
use App\Library\GbpPublishing\FakeGbpPublishingClient;
use App\Library\GoogleBusinessProfile\Contracts\GoogleBusinessProfileReadClient;
use App\Library\GoogleBusinessProfile\FakeGoogleBusinessProfileReadClient;
use App\Mail\AgencySeoReportMail;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoGeoScan;
use App\Models\AgencySeoTask;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessGoogleLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\AgencySeo\Concerns\AgencySeoScenario;
use Tests\Feature\AgencySeo\Concerns\FakeGbpProfile;
use Tests\Feature\AgencySeo\Concerns\FakeGoogleSeoClient;
use Tests\Feature\AgencySeo\Concerns\FakeKeywordData;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Every external provider behind a fake: Google data, keyword research, profile edits, grid schedules, reports, AI. */
class IntegrationsTest extends TestCase
{
    use AgencySeoScenario;
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/Concerns/FakeProviders.php';
        $this->setUpScenario();
    }

    private function owner()
    {
        return $this->ctx['agencyOwner']->user;
    }

    private function agency()
    {
        return $this->ctx['agencyWorkspace']->fresh();
    }

    public function test_search_console_and_analytics_connect_sync_and_disconnect(): void
    {
        $this->app->instance(GoogleSeoClient::class, new FakeGoogleSeoClient);
        $business = $this->ctx['clientBusiness'];
        $this->authenticateAs($this->ctx['agencyOwner']);
        $base = [$this->agency()->uid, $business->uid];

        foreach (['search_console' => 'sc-domain:snapbooth.test', 'analytics' => 'properties/123'] as $product => $property) {
            $redirect = $this->get(route('customer.workspaces.agency.seo.client.google.connect', [...$base, $product]))->headers->get('Location');
            parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
            $this->get(route('customer.agency.seo.google.callback', ['state' => $query['state'].'x', 'code' => 'c']))->assertNotFound();
            $this->get(route('customer.agency.seo.google.callback', ['state' => $query['state'], 'code' => 'c']))->assertRedirect();
            $this->post(route('customer.workspaces.agency.seo.client.google.property', [...$base, $product]), ['property' => 'properties/999'])->assertSessionHas('status', 'error');
            $this->post(route('customer.workspaces.agency.seo.client.google.property', [...$base, $product]), ['property' => $property])->assertSessionHas('status', 'success');
        }
        $connection = BusinessGoogleConnection::query()->where('business_id', $business->id)->where('product', 'search_console')->firstOrFail();
        $this->assertStringNotContainsString('refresh-c', (string) $connection->getRawOriginal('refresh_token_encrypted'), 'Stored encrypted.');

        $summary = GoogleSeoSync::summary($business->id, now()->subDays(28), now());
        $this->assertSame(7, $summary['clicks']);
        $this->assertSame(12, $summary['sessions']);
        $this->assertSame('photo booth rental toronto', $summary['queries'][0]['item']);
        $this->get(route('customer.workspaces.agency.seo.client', [...$base, 'tab' => 'connections']))->assertOk()->assertSee('Snap Booth');

        $this->post(route('customer.workspaces.agency.seo.client.google.disconnect', [...$base, 'search_console']))->assertSessionHas('status', 'success');
        $this->assertNull($connection->fresh()->getRawOriginal('refresh_token_encrypted'));
    }

    public function test_keyword_research_needs_the_owner_and_is_bought_once_a_month_under_the_maximum(): void
    {
        $fake = new FakeKeywordData;
        $this->app->instance(KeywordDataProvider::class, $fake);
        config(['agency_seo.research.enabled' => true]);
        $business = $this->ctx['clientBusiness'];
        $runner = app(KeywordResearchRunner::class);

        try {
            $runner->run($this->agency(), $business);
            $this->fail('Spent without authorization.');
        } catch (ExecutionRefused) {
        }
        try {
            app(SpendGate::class)->authorize($this->ctx['clientOwner']->user, $this->agency(), $business, SpendGate::KEYWORD_RESEARCH, [], 1_000_000);
            $this->fail('A non-owner authorized spending.');
        } catch (ExecutionRefused) {
        }
        $this->assertSame(0, $fake->calls);

        app(SpendGate::class)->authorize($this->owner(), $this->agency(), $business, SpendGate::KEYWORD_RESEARCH, [], 1_000);
        try {
            $runner->run($this->agency(), $business);
            $this->fail('Exceeded the maximum.');
        } catch (ExecutionRefused $e) {
            $this->assertStringContainsString('maximum', $e->getMessage());
        }

        app(SpendGate::class)->authorize($this->owner(), $this->agency(), $business, SpendGate::KEYWORD_RESEARCH, [], 1_000_000);
        $this->assertGreaterThan(0, $runner->run($this->agency(), $business));
        $this->assertSame(0, $runner->run($this->agency(), $business), 'A second run this month buys nothing.');
        $this->assertSame(1, $fake->calls);
        $this->assertSame(116_000, SpendGate::spentThisMonth($this->agency()->id, SpendGate::KEYWORD_RESEARCH));
        $metric = collect(KeywordResearchRunner::metrics($business->id))->firstWhere('volume', 320);
        $this->assertSame(22, $metric['difficulty']);
        $this->assertDatabaseHas('agency_seo_competitors', ['business_id' => $business->id, 'name' => 'rivalbooths.test', 'source' => 'organic']);
    }

    public function test_the_dataforseo_adapter_reads_the_documented_response_shape(): void
    {
        config(['seo.rank_tracking.dataforseo' => ['login' => 'l', 'password' => 'p', 'base_url' => 'https://api.dataforseo.test']]);
        Http::fake(['*/search_volume/live' => Http::response(['cost' => 0.09, 'tasks' => [['status_code' => 20000, 'result' => [['keyword' => 'photo booth', 'search_volume' => 50, 'competition_index' => 12, 'cpc' => 1.5]]]]])]);

        $result = app(\App\Library\AgencySeo\Research\DataForSeoKeywordProvider::class)->volumes(['photo booth'], 2124);

        $this->assertSame(90_000, $result['cost']);
        $this->assertSame(50, $result['items']['photo booth']['volume']);
    }

    private function googleProfile(): FakeGbpProfile
    {
        $business = $this->ctx['clientBusiness'];
        config(['services.google_business_profile.client_id' => 'id', 'services.google_business_profile.client_secret' => 'secret']);
        $connection = BusinessGoogleConnection::create(['business_id' => $business->id, 'state' => \App\Enums\GoogleBusinessProfile\GoogleConnectionState::Active,
            'product' => 'business_profile', 'refresh_token_encrypted' => 'token', 'granted_scopes' => 'https://www.googleapis.com/auth/business.manage', 'connected_at' => now()]);
        BusinessGoogleLocation::create(['business_google_connection_id' => $connection->id, 'business_id' => $business->id,
            'business_location_id' => $business->locations()->first()->id, 'provider_account_resource_name' => 'accounts/1',
            'provider_location_resource_name' => 'locations/1', 'has_voice_of_merchant' => true]);
        $fake = new FakeGbpProfile;
        $this->app->instance(GbpProfileClient::class, $fake);
        $this->app->instance(GoogleBusinessProfileReadClient::class, new FakeGoogleBusinessProfileReadClient(app(\App\Library\GoogleBusinessProfile\GoogleBusinessProfileCallBudget::class)));
        $this->app->instance(GbpPublishingClient::class, new FakeGbpPublishingClient);

        return $fake;
    }

    public function test_the_profile_is_audited_and_approved_edits_are_sent_verified_and_undone(): void
    {
        $fake = $this->googleProfile();
        $this->refresh();
        foreach (['GBP-DESCRIPTION', 'GBP-WEBSITE', 'GBP-SERVICES', 'GBP-CATEGORY', 'GBP-APPOINTMENT', 'GBP-PHOTOS', 'GBP-DUPLICATE'] as $rule) {
            $this->task($rule);
        }
        $this->assertSame([], $fake->writes, 'An audit writes nothing.');

        // Writes are off by default.
        $task = $this->approve($this->task('GBP-WEBSITE'));
        $this->assertSame(TaskStatus::Blocked, $task->status);
        $this->assertSame([], $fake->writes);

        config(['agency_seo.gbp_writes.enabled' => true]);
        $description = $this->approve($this->task('GBP-DESCRIPTION'));
        $this->assertSame(TaskStatus::Verified, $description->status, (string) $description->failure_reason);
        $this->assertStringContainsString('Photo Booth Rental', $fake->profile['profile']['description']);

        foreach (['GBP-SERVICES', 'GBP-CATEGORY', 'GBP-APPOINTMENT'] as $rule) {
            $done = $this->approve($this->task($rule));
            $this->assertSame(TaskStatus::Verified, $done->status, $rule.' '.$done->failure_reason);
        }

        app(Approvals::class)->rollback($this->owner(), $this->agency(), $description->uid);
        $this->assertArrayNotHasKey('description', $fake->profile['profile']);
    }

    public function test_an_edit_is_not_sent_over_a_value_that_changed_on_google(): void
    {
        $fake = $this->googleProfile();
        config(['agency_seo.gbp_writes.enabled' => true]);
        $this->refresh();
        $fake->profile['profile'] = ['description' => 'Written by the client on Google yesterday.'];

        $task = $this->approve($this->task('GBP-DESCRIPTION'));

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame([], $fake->writes);
    }

    public function test_scheduled_grid_scans_run_once_a_period_and_feed_trends_and_weak_areas(): void
    {
        config(['agency_seo.geo_grid.enabled' => true]);
        $geo = new class implements GeoRankProvider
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
                return array_map(fn (array $p) => [['name' => 'Rival Booths', 'domain' => 'rival.test', 'position' => 1],
                    ['name' => 'Snap Booth Co', 'domain' => null, 'position' => $p['lat'] > 43.65 ? 9 : 2]], $points);
            }
        };
        $this->app->instance(GeoRankProvider::class, $geo);
        $schedule = app(GeoSchedule::class);
        $business = $this->ctx['clientBusiness'];
        $this->assertSame(0, $schedule->runDue(), 'Nothing runs without authorization.');

        $auth = $schedule->authorize($this->owner(), $this->agency(), $business, ['photo booth toronto'], 3, 5, 'monthly');
        $this->assertSame(18_000, $auth->max_monthly_micros);
        $this->assertSame(1, $schedule->runDue());
        $auth->refresh()->update(['next_run_at' => now()]);
        $this->assertSame(0, $schedule->runDue(), 'The same month is not bought twice.');
        $this->assertSame(1, AgencySeoGeoScan::query()->count());
        $this->assertSame('Rival Booths', GeoTrends::competitors($business->id)[0]['name']);
        $this->assertSame('north', GeoTrends::weakAreas($business->id)[0]['direction']);
        $this->refresh();
        $this->assertStringContainsString('north', $this->task('GEO-WEAK')->title);

        app(ReportDelivery::class)->authorize($this->owner(), $this->agency(), $business, ['client@example.test']);
        $this->authenticateAs($this->ctx['agencyOwner']);
        foreach (['connections', 'rankings', 'competitors'] as $tab) {
            $this->get(route('customer.workspaces.agency.seo.client', [$this->agency()->uid, $business->uid, 'tab' => $tab]))->assertOk()
                ->assertSee($tab === 'connections' ? 'client@example.test' : 'Rival Booths');
        }
    }

    public function test_the_monthly_report_is_a_pdf_and_is_emailed_only_once_after_authorization(): void
    {
        Mail::fake();
        config(['agency_seo.report_email.enabled' => true]);
        $business = $this->ctx['clientBusiness'];
        $this->refresh();
        $report = app(MonthlyReports::class)->build($this->agency(), $business, now()->subMonthNoOverflow());

        $pdf = ReportPdf::render($report->data);
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('(Snap Booth Co)', $pdf);
        $this->assertStringContainsString('not measured', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);

        $delivery = app(ReportDelivery::class);
        $this->assertSame(0, $delivery->deliver());
        Mail::assertNothingSent();
        $delivery->authorize($this->owner(), $this->agency(), $business, ['client@example.test']);
        $this->assertSame(1, $delivery->deliver());
        $this->assertSame(0, $delivery->deliver());
        Mail::assertSent(AgencySeoReportMail::class, 1);

        $token = app(MonthlyReports::class)->share($report->fresh());
        $this->get(route('agency-seo.shared-report.pdf', [$token]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_ai_rewrites_only_when_authorized_and_unsupported_claims_are_discarded(): void
    {
        $fake = new FakeAiCompletionClient;
        $this->app->instance(AiCompletionClient::class, $fake);
        config(['services.openai.active' => true, 'agency_seo.ai_content.enabled' => true]);

        $this->refresh();
        $this->assertSame(0, DB::table('agency_seo_spend')->count(), 'No paid call without authorization.');
        $this->assertSame(['template'], AgencySeoContent::query()->distinct()->pluck('source')->all());

        app(SpendGate::class)->authorize($this->owner(), $this->agency(), $this->ctx['clientBusiness'], SpendGate::AI_CONTENT, [], 2_000_000);
        AgencySeoContent::query()->delete();
        AgencySeoTask::query()->delete();
        $fake->setDefaultResult(AiCompletionResult::success(content: 'With over 20 years of award-winning service we guarantee the best booth.', providerModel: 'fake', inputTokens: 100, outputTokens: 20));
        $this->refresh();

        $this->assertSame(['template'], AgencySeoContent::query()->distinct()->pluck('source')->all());
        foreach (AgencySeoContent::query()->get() as $content) {
            $this->assertStringNotContainsString('20 years', $content->body);
        }
    }
}
