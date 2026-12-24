<?php

namespace Tests\Feature\Insights;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Jobs\Insights\GenerateInsightReports;
use App\Library\Insights\InsightReportService;
use App\Library\Insights\PlatformInsights;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use App\Library\Insights\ReportPresenter;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\BusinessInsightReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/** Stored aggregates, the briefing, the scheduled command and the Agency overview. */
class InsightReportsTest extends TestCase
{
    use CreatesGrowthFixtures;
    use RefreshDatabase;
    use Concerns\CreatesInsightFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_insights.enabled' => true]);
        $this->setUpGrowthBusiness();
        $this->travelTo('2027-06-16 15:00:00'); // a Wednesday
        $this->business->forceFill(['timezone' => 'America/New_York'])->save();
    }

    public function test_windows_are_completed_periods_in_the_business_timezone(): void
    {
        $reports = app(InsightReportService::class);
        $now = CarbonImmutable::parse('2027-06-16 02:00:00'); // still the 15th in New York
        $dates = fn (string $period) => array_map(fn ($d) => $d->toDateString(), $reports->window($period, 'America/New_York', $now));

        $this->assertSame(['2027-06-13', '2027-06-14', '2027-06-15'], $dates('daily'));
        $this->assertSame(['2027-05-31', '2027-06-07', '2027-06-14'], $dates('weekly'));
        $this->assertSame(['2027-04-01', '2027-05-01', '2027-06-01'], $dates('monthly'));
    }

    public function test_a_report_counts_only_its_own_local_day_and_is_built_once(): void
    {
        $inside = $this->unansweredDeal(1, 50000, 'Yesterday');
        $outside = $this->unansweredDeal(1, 50000, 'Today local');
        DB::table('crm_opportunities')->where('id', $inside->id)->update(['created_at' => '2027-06-15 05:00:00']); // 01:00 on the 15th, New York
        DB::table('crm_opportunities')->where('id', $outside->id)->update(['created_at' => '2027-06-16 05:00:00']); // already the 16th

        $reports = app(InsightReportService::class);
        $report = $reports->ensure($this->business, 'daily');

        $this->assertSame(1, $report->payload['current']['crm']['new_leads']);
        $this->assertNull($report->payload['current']['crm']['win_rate_percent'], 'no closed deals is not a 0% win rate');
        $this->assertSame($report->id, $reports->ensure($this->business, 'daily')->id);
        $this->assertSame(1, BusinessInsightReport::query()->count());

        $shown = app(ReportPresenter::class)->present($report, ['crm']);
        $this->assertSame(['crm'], array_keys($shown['sections']));
        $this->assertNull($shown['sections']['crm']['metrics'][0]['change']['percent'], 'no percentage from a tiny base');
        $this->assertSame('Not enough data', collect($shown['sections']['crm']['metrics'])->firstWhere('key', 'win_rate_percent')['display']);
    }

    public function test_the_briefing_numbers_match_the_records(): void
    {
        $deal = $this->unansweredDeal(1, 50000, 'Yesterday');
        DB::table('crm_opportunities')->where('id', $deal->id)->update(['created_at' => '2027-06-15 14:00:00']);
        $this->document('signed', ['signed_at' => now()->subDays(20)], [[85000, -3, 'pending', 'deposit']]);
        DB::table('crm_opportunities')->where('id', '!=', $deal->id)->delete();

        [$owner] = [\App\Models\Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail()];
        $this->authenticateAs($owner);

        $briefing = $this->getJson(route('customer.workspaces.businesses.insights.briefing', [$this->workspace->uid, $this->business->uid]))->assertOk()->json();
        $text = implode(' ', array_column($briefing['lines'], 'text'));

        $this->assertStringContainsString('1 new lead', $text);
        $this->assertStringContainsString('1 lead is still waiting', $text);
        $this->assertStringContainsString('$850', $text);
        $this->assertSame('America/New_York', $briefing['timezone']);
        $this->assertSame('2027-06-15', substr($briefing['date'], 0, 10));
    }

    public function test_the_command_queues_after_local_morning_only_and_sends_nothing(): void
    {
        Queue::fake();
        Mail::fake();
        Notification::fake();

        $this->travelTo('2027-06-16 08:00:00'); // 04:00 in New York
        Artisan::call('insights:generate');
        Queue::assertNotPushed(GenerateInsightReports::class, fn ($job) => $job->businessId === $this->business->id);

        $this->travelTo('2027-06-16 15:00:00');
        Artisan::call('insights:generate');
        Queue::assertPushed(GenerateInsightReports::class, fn ($job) => $job->businessId === $this->business->id);

        app()->call([new GenerateInsightReports($this->business->id), 'handle']);
        $this->assertSame(3, BusinessInsightReport::query()->where('business_id', $this->business->id)->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        config(['business_insights.enabled' => false]);
        BusinessInsightReport::query()->delete();
        app()->call([new GenerateInsightReports($this->business->id), 'handle']);
        $this->assertSame(0, BusinessInsightReport::query()->count());
    }

    public function test_the_agency_overview_shows_only_its_own_linked_clients(): void
    {
        [$agencyOwner, , $agency] = $this->tenant(WorkspacePlanTier::Agency, 'Agency Co', 'Agency WS');
        [, $clientBusiness, $client] = $this->tenant(WorkspacePlanTier::Growth, 'Linked Client Co', 'Linked Client');
        [, , $stranger] = $this->tenant(WorkspacePlanTier::Growth, 'Unrelated Co', 'Unrelated Client');
        app(AgencyClientRelationshipManager::class)->create((int) $agencyOwner->user_id, $agency, $client);

        $this->business = $clientBusiness;
        $this->workspace = $client;
        $this->primaryLocation = $this->growthLocation();
        $this->unansweredDeal(48, 70000, 'PrivateContactName');
        $this->evaluateGrowth();

        $url = route('customer.workspaces.agency-insights.index', $agency->uid);
        $this->authenticateAs($agencyOwner, ['business_advisor']);
        $data = $this->getJson($url)->assertOk()->json();

        $this->assertSame(1, $data['total']);
        $this->assertSame('Linked Client Co', $data['clients'][0]['name']);
        $this->assertGreaterThanOrEqual(1, $data['clients'][0]['open']);
        $this->assertStringNotContainsString('PrivateContactName', json_encode($data));
        $this->get($url)->assertOk()->assertSee('Linked Client Co')->assertDontSee('Unrelated Co');

        [$other] = $this->crmTenant('Other Co', 'Other WS');
        $this->authenticateAs($other, ['business_advisor']);
        $this->get($url)->assertNotFound();
    }

    public function test_platform_insights_are_aggregate_counts_for_administrators_only(): void
    {
        $this->travelBack();
        $this->unansweredDeal(48, 70000, 'PrivateContactName');
        $this->evaluateGrowth();
        $platform = app(PlatformInsights::class);

        $admin = User::create([
            'first_name' => 'Platform', 'last_name' => 'Admin', 'email' => 'platform-admin@example.test',
            'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);
        $summary = $platform->summary((int) $admin->id);

        $this->assertSame(['type', 'title', 'businesses', 'findings'], array_keys($summary[0]));
        $this->assertStringNotContainsString($this->business->name, json_encode($summary));

        $this->expectException(AuthorizationException::class);
        $platform->summary((int) $this->business->customer_id);
    }
}
