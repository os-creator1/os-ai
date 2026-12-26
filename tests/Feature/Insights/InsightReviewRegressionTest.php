<?php

namespace Tests\Feature\Insights;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Entitlement\WorkspaceEntitlementOverrideState;
use App\Enums\Workspace\WorkspaceMemberModule;
use App\Jobs\Insights\GenerateInsightReports;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Growth\GrowthOpportunityEligibility;
use App\Library\Growth\GrowthOpportunityReader;
use App\Library\Growth\GrowthViewer;
use App\Library\Growth\Signals\MarketSignalReader;
use App\Library\Growth\Signals\ScheduleSignalReader;
use App\Library\Growth\Signals\SignalFacts;
use App\Library\Insights\DailyBriefing;
use App\Library\Insights\Events\EventIntelligence;
use App\Library\Insights\Events\EventRecords;
use App\Library\Insights\InsightActions;
use App\Library\Insights\InsightReportService;
use App\Library\Insights\ReportPresenter;
use App\Library\Insights\ResponseTimes;
use App\Library\Insights\Revenue\RevenueOpportunities;
use App\Library\Insights\SectionAccess;
use App\Models\BusinessInsightReport;
use App\Models\Customer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/** One test per defect found in review of the insights branch. */
class InsightReviewRegressionTest extends TestCase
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
    }

    private function actAsOwner(array $permissions = ['business_advisor', 'view_contact', 'payments_contracts', 'access_backend', 'chat_box']): void
    {
        $this->authenticateAs(Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail(), $permissions);
    }

    public function test_the_briefing_shows_no_appointments_when_the_calendar_is_not_available(): void
    {
        $this->appointment(now()->addHour(), 60, ['title' => 'Private consultation']);
        $user = User::query()->findOrFail($this->business->customer_id);
        $restricted = GrowthViewer::forTest((int) $user->id, [(int) $this->primaryLocation->id], false);

        $this->actAsOwner();
        $briefing = app(DailyBriefing::class)->build($this->business, $user->fresh(), $restricted, $this->workspace->uid);
        $this->assertSame(['Private consultation'], array_column($briefing['today']['appointments'], 'what'));
        $this->assertSame([], $briefing['lines'], 'Business-wide figures stay with people who have every Location');

        $admin = User::create([
            'first_name' => 'Platform', 'last_name' => 'Owner', 'email' => 'insights-admin@example.test',
            'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);
        app(EntitlementManager::class)->createOrChangeOverride(
            $this->workspace, PlatformFeature::Calendar, WorkspaceEntitlementOverrideState::Deny, (int) $admin->id, 'Insights test: no calendar.',
        );
        $briefing = app(DailyBriefing::class)->build($this->business, $user->fresh(), $restricted, $this->workspace->uid);
        $this->assertNull($briefing['today']['appointments']);
    }

    public function test_a_restricted_member_does_not_see_business_wide_signal_totals(): void
    {
        $this->actAsOwner();
        $this->missedCall('+15550007777');
        $this->evaluateGrowth();
        $user = (int) $this->business->customer_id;
        $reader = app(GrowthOpportunityReader::class);
        $wide = fn (GrowthViewer $viewer) => $reader->base($this->business, $viewer)->whereNull('location_id')->pluck('type')->all();

        $this->assertContains('responses.missed_calls:v1', $wide(GrowthViewer::forTest($user, [], true)));
        $this->assertNotContains('responses.missed_calls:v1', $wide(GrowthViewer::forTest($user, [(int) $this->primaryLocation->id], false)));
    }

    public function test_reports_grant_each_ad_provider_and_newsletters_on_their_own_permission(): void
    {
        $user = User::query()->findOrFail($this->business->customer_id);
        $this->actAsOwner(['business_advisor', 'chat_box', 'view_google_ads', 'access_backend']);
        $sections = app(SectionAccess::class)->allowed($this->business, $user->fresh());

        $this->assertNotContains('ads.meta', $sections);
        $this->assertNotContains('marketing.email', $sections);
        $this->assertContains('marketing.sms', $sections);

        $report = app(ReportPresenter::class)->present(
            app(InsightReportService::class)->ensure($this->business, 'weekly'),
            ['ads', 'ads.google', 'marketing', 'marketing.sms'],
        );

        $this->assertSame(['google_spend_micros'], array_column($report['sections']['ads']['metrics'], 'key'));
        $this->assertSame(['sms_campaigns'], array_keys($report['sections']['marketing']['breakdowns']));
    }

    public function test_leave_and_closed_dates_are_not_offered_as_open_days(): void
    {
        $staff = (int) $this->business->customer_id;

        foreach (range(0, 6) as $day) {
            DB::table('staff_availability_rules')->insert([
                'business_location_id' => $this->primaryLocation->id, 'staff_user_id' => $staff, 'day_of_week' => $day,
                'start_time' => '09:00:00', 'end_time' => '17:00:00', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->appointment(now()->addDay(), 60);
        $zone = $this->business->timezone ?: config('app.timezone');
        $date = fn (int $ahead) => CarbonImmutable::now($zone)->startOfDay()->addDays($ahead);
        DB::table('staff_availability_day_overrides')->insert([
            'business_location_id' => $this->primaryLocation->id, 'staff_user_id' => $staff,
            'local_date' => $date(3)->toDateString(), 'windows' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('staff_time_off')->insert([
            'staff_user_id' => $staff, 'start_at' => $date(5)->setTimezone(config('app.timezone')),
            'end_at' => $date(7)->setTimezone(config('app.timezone')), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $facts = new SignalFacts();
        (new \ReflectionMethod(ScheduleSignalReader::class, 'availabilityGaps'))
            ->invoke(app(ScheduleSignalReader::class), $this->business, CarbonImmutable::now(), $facts);
        $dates = (new \ReflectionProperty(SignalFacts::class, 'signals'))->getValue($facts)['availability_gaps'][0]['dates'];

        $this->assertContains($date(4)->toDateString(), $dates);

        foreach ([3, 5, 6] as $closed) {
            $this->assertNotContains($date($closed)->toDateString(), $dates);
        }
    }

    public function test_the_business_is_not_counted_as_its_own_competitor(): void
    {
        $this->business->forceFill(['name' => 'Snap Booth Co.', 'website_url' => 'https://www.snapbooth.example'])->save();
        $reader = app(MarketSignalReader::class);
        $listings = json_encode([
            ['name' => 'Snap Booth Co', 'domain' => null, 'position' => 1],
            ['name' => 'Snap Booth (Downtown)', 'domain' => 'snapbooth.example', 'position' => 2],
            ['name' => 'Rival Booths', 'domain' => 'rival.example', 'position' => 3],
        ]);
        $scan = DB::table('agency_seo_geo_scans')->insertGetId([
            'agency_workspace_id' => $this->workspace->id, 'business_id' => $this->business->id, 'keyword' => 'photo booth',
            'grid_size' => 3, 'radius_km' => 5, 'center_lat' => 1, 'center_lng' => 1, 'status' => 'completed',
            'idempotency_key' => (string) Str::uuid(), 'provider' => 'fake', 'completed_at' => now()->subDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('agency_seo_geo_points')->insert([
            'scan_id' => $scan, 'row' => 0, 'col' => 0, 'lat' => 1, 'lng' => 1, 'status' => 'found', 'position' => 1, 'competitors' => $listings,
        ]);

        [$count] = (new \ReflectionMethod(MarketSignalReader::class, 'shares'))
            ->invoke($reader, $this->business, CarbonImmutable::now()->subDays(30), CarbonImmutable::now());

        $this->assertSame(['Rival Booths' => 1], $count);
    }

    public function test_a_failed_send_is_not_counted_as_a_reply(): void
    {
        $this->conversation([['incoming', 3], ['outgoing', 2, 'failed']]);

        $measured = app(ResponseTimes::class)->measure($this->business, CarbonImmutable::now()->subDay(), CarbonImmutable::now());

        $this->assertSame(0, $measured['sample']);
    }

    public function test_event_payment_findings_need_payments_and_contracts(): void
    {
        $eligibility = app(GrowthOpportunityEligibility::class);
        $admin = User::create([
            'first_name' => 'Platform', 'last_name' => 'Owner', 'email' => 'events-admin@example.test',
            'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);
        app(EntitlementManager::class)->createOrChangeOverride(
            $this->workspace, PlatformFeature::PaymentsContracts, WorkspaceEntitlementOverrideState::Deny, (int) $admin->id, 'Insights test: no payments.',
        );
        $blocked = $eligibility->ineligibleTypes($this->business->fresh());

        $this->assertContains('events.without_payment:v1', $blocked);
        $this->assertContains('events.unsigned_contract:v1', $blocked);
        $this->assertNotContains('events.missing_venue:v1', $blocked);
        $this->assertContains('schedule.balance_due_before_booking:v1', $blocked);
        $this->assertNotContains('schedule.conflicts:v1', $blocked);
    }

    public function test_an_older_event_still_comes_up_for_its_next_anniversary(): void
    {
        $contact = $this->crmContact($this->business)->id;
        $deal = $this->unansweredDeal();
        DB::table('crm_opportunities')->where('id', $deal->id)->update([
            'contact_id' => $contact, 'status' => 'won', 'won_at' => '2025-03-01 12:00:00', 'event_date' => '2025-06-25',
        ]);

        $report = app(RevenueOpportunities::class)->analyse($this->business, ['crm']);
        $found = collect($report['categories'])->firstWhere('key', 'recurring_date');

        $this->assertNotNull($found);
        $this->assertSame(1, $found['count']);
    }

    public function test_every_recent_report_is_eventually_rechecked(): void
    {
        $reports = app(InsightReportService::class);

        foreach (range(30, 1) as $daysAgo) {
            $reports->ensure($this->business, 'daily', CarbonImmutable::now()->subDays($daysAgo - 1));
        }

        $oldest = BusinessInsightReport::query()->orderBy('period_start')->firstOrFail();
        $checkedAt = $oldest->checked_at->toDateTimeString();

        foreach (range(1, 2) as $run) {
            $this->travel(21)->hours();
            $reports->refreshRecent($this->business);
        }

        $this->assertNotSame($checkedAt, $oldest->refresh()->checked_at->toDateTimeString());
    }

    public function test_the_sweep_is_not_used_up_by_skipped_businesses_or_stopped_by_a_page_visit(): void
    {
        Queue::fake();
        $this->travelTo('2027-06-16 20:00:00');
        // A page visit stored yesterday's report; the job has not run yet.
        app(InsightReportService::class)->ensure($this->business, 'daily');

        Artisan::call('insights:generate');
        Queue::assertPushed(GenerateInsightReports::class, fn ($job) => $job->businessId === $this->business->id);

        app()->call([new GenerateInsightReports($this->business->id), 'handle']);
        Queue::fake();
        Artisan::call('insights:generate');
        Queue::assertNotPushed(GenerateInsightReports::class, fn ($job) => $job->businessId === $this->business->id);

        // One the job skips is marked too, so it does not take a place in the next run.
        $this->travel(1)->days();
        DB::table('workspace_plan_features')->where('feature_key', 'ai_coo_basic')->delete();
        app()->call([new GenerateInsightReports($this->business->id), 'handle']);
        Queue::fake();
        Artisan::call('insights:generate');
        Queue::assertNotPushed(GenerateInsightReports::class, fn ($job) => $job->businessId === $this->business->id);
    }

    public function test_a_returning_customers_earlier_payment_does_not_cover_the_new_event(): void
    {
        $old = $this->document('paid', [], [[50000, -200, 'paid']]);
        $contact = (int) DB::table('business_documents')->where('id', $old)->value('contact_id');
        DB::table('business_documents')->where('id', $old)->update(['created_at' => now()->subYear()]);
        $this->successfulPayment($old, 50000);

        $deal = $this->wonDeal(['contact_id' => $contact, 'event_date' => now()->addDays(10)->toDateString()]);
        $records = app(EventRecords::class);
        $events = $records->upcoming($this->business, CarbonImmutable::now(), 30);

        $this->assertSame([$deal], $records->withoutPayment($this->business, $events)->pluck('id')->all());

        DB::table('business_documents')->where('id', $old)->update(['crm_opportunity_id' => $deal]);
        $this->assertCount(0, $records->withoutPayment($this->business, $events));
    }

    public function test_revenue_per_event_is_net_of_refunds(): void
    {
        foreach (range(1, 5) as $i) {
            $this->wonDeal(['event_date' => now()->addDays($i)->toDateString()]);
        }

        $deal = $this->wonDeal(['event_date' => now()->addDays(20)->toDateString()]);
        $document = $this->document('paid', ['crm_opportunity_id' => $deal], [[100000, -5, 'paid']]);
        $payment = $this->successfulPayment($document, 100000);
        $this->refund($payment, 40000);

        $result = app(EventIntelligence::class)->analyse($this->business, ['crm', 'documents']);

        $this->assertSame(60000, $result['revenue_per_event']['USD']['average_minor']);
    }

    public function test_an_overdue_balance_and_deposit_are_both_owed(): void
    {
        $this->document('signed', ['signed_at' => now()->subDays(20)], [[50000, -5, 'pending', 'balance'], [20000, -9, 'pending', 'deposit']]);

        $result = app(RevenueOpportunities::class)->analyse($this->business, ['documents']);

        $this->assertSame(1, $result['customers']);
        $this->assertSame(['USD' => 70000], $result['totals']['owed']);
    }

    public function test_reminders_are_offered_only_where_something_is_overdue(): void
    {
        $actions = app(InsightActions::class);
        $user = (int) $this->business->customer_id;

        $this->assertNotNull($actions->for($this->business, $user, 'payments.overdue_balance:v1', []));

        foreach (['payments.upcoming_due:v1', 'events.without_payment:v1', 'documents.signed_unpaid:v1'] as $type) {
            $this->assertNull($actions->for($this->business, $user, $type, []), $type);
        }
    }

    public function test_campaign_findings_follow_the_modules_hidden_from_a_member(): void
    {
        $this->assertContains('outreach', WorkspaceMemberModule::Conversations->growthDomains());
        $this->assertContains('outreach', WorkspaceMemberModule::Automations->growthDomains());
    }

    public function test_the_duplicate_contacts_finding_lists_the_contacts(): void
    {
        $this->actAsOwner();
        $first = $this->crmContact($this->business);
        $second = $this->crmContact($this->business);
        $this->emailFor($first, 'same@example.test');
        $this->emailFor($second, 'same@example.test');
        $this->evaluateGrowth();

        $ids = [$this->workspace->uid, $this->business->uid];
        $insight = collect($this->getJson(route('customer.workspaces.businesses.insights.feed', $ids) . '?limit=50')->json('insights'))
            ->firstWhere('type', 'leads.duplicate_contacts:v1');
        $this->assertNotNull($insight);

        $detail = $this->getJson(route('customer.workspaces.businesses.insights.show', [...$ids, $insight['id']]))->assertOk()->json();

        $this->assertCount(1, $detail['affected_records']);
        $this->assertStringStartsWith('Contact ending ', $detail['affected_records'][0]['label']);
    }

    private function wonDeal(array $attributes = []): int
    {
        $deal = $this->deal($this->business, title: 'Wedding booth');
        DB::table('crm_opportunities')->where('id', $deal->id)->update(array_merge(['status' => 'won', 'won_at' => now()->subDays(5)], $attributes));

        return (int) $deal->id;
    }

    private function successfulPayment(int $documentId, int $amount): int
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $id = DB::table('business_document_payments')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_id' => $this->business->id, 'business_document_id' => $documentId,
            'status' => 'succeeded', 'amount_minor' => $amount, 'currency_code' => 'USD', 'succeeded_at' => now()->subDays(2),
            'local_idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ] + $this->requiredColumns('business_document_payments'));
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        return $id;
    }

    private function refund(int $paymentId, int $amount): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('business_document_refunds')->insert([
            'uid' => (string) Str::uuid(), 'business_id' => $this->business->id, 'business_document_payment_id' => $paymentId,
            'status' => 'succeeded', 'amount_minor' => $amount, 'succeeded_at' => now()->subDay(),
            'local_idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ] + $this->requiredColumns('business_document_refunds'));
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** Placeholder values for any other column the table insists on. */
    private function requiredColumns(string $table): array
    {
        $given = ['uid', 'business_id', 'business_document_id', 'business_document_payment_id', 'status', 'amount_minor', 'currency_code', 'succeeded_at', 'local_idempotency_key', 'created_at', 'updated_at', 'id'];
        $out = [];

        foreach (DB::select("SHOW COLUMNS FROM {$table}") as $column) {
            if ($column->Null === 'NO' && $column->Default === null && ! in_array($column->Field, $given, true)) {
                $out[$column->Field] = str_contains($column->Type, 'int') ? 1 : (str_contains($column->Type, 'time') ? now() : substr((string) Str::uuid(), 0, 3));
            }
        }

        return $out;
    }

    private function emailFor(object $contact, string $email): void
    {
        $field = DB::table('contact_group_fields')->where('contact_group_id', $contact->group_id)->where('tag', 'EMAIL')->value('id')
            ?? DB::table('contact_group_fields')->insertGetId([
                'uid' => (string) Str::uuid(), 'contact_group_id' => $contact->group_id, 'label' => 'Email', 'type' => 'text', 'tag' => 'EMAIL',
                'visible' => true, 'required' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        DB::table('contacts_custom_field')->insert([
            'contact_id' => $contact->id, 'field_id' => $field, 'value' => $email, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
