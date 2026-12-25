<?php

namespace Tests\Feature\Insights;

use App\Library\Growth\GrowthViewer;
use App\Library\Insights\InsightFeed;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\Feature\Insights\Concerns\CreatesInsightFixtures;
use Tests\TestCase;

/** The record-by-record plan behind a recommendation. */
class InsightActionPlanTest extends TestCase
{
    use CreatesGrowthFixtures;
    use CreatesInsightFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_insights.enabled' => true, 'opportunity.enabled' => true]);
        $this->setUpGrowthBusiness();
        $this->travelTo('2027-06-16 15:00:00');
    }

    private function actingAsOwner(): void
    {
        $this->authenticateAs(Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail(), ['business_advisor', 'view_contact', 'chat_box']);
    }

    private function open(string $type): object
    {
        $this->evaluateGrowth();

        return $this->growthOpportunities()->firstWhere('type', $type) ?? $this->fail($type . ' was not raised');
    }

    private function viewer(): GrowthViewer
    {
        return GrowthViewer::resolve(app(LocationAccessGuard::class), (int) $this->business->customer_id, $this->business);
    }

    private function plan(string $uid): ?array
    {
        return app(InsightFeed::class)->actionPlan($this->business, $this->viewer(), $this->workspace->uid, $uid);
    }

    public function test_waiting_customers_are_listed_with_their_conversation_and_a_draft(): void
    {
        $this->actingAsOwner();
        $this->conversation([['incoming', 30]]);
        $plan = $this->plan($this->open('conversations.inbound_awaiting_reply:v1')->uid);

        $this->assertCount(1, $plan['items']);
        $this->assertNotEmpty($plan['items'][0]['history']);
        $this->assertSame('draft_reply', $plan['items'][0]['actions'][0]['tool']);
        $this->assertSame('draft', $plan['items'][0]['actions'][0]['kind']);
    }

    public function test_a_blacklisted_number_is_listed_but_offered_no_message(): void
    {
        $this->actingAsOwner();
        $this->conversation([['incoming', 30]]);
        DB::table('blacklists')->insert([
            'uid' => uniqid(), 'user_id' => $this->business->customer_id, 'business_id' => $this->business->id,
            'number' => '15550002222', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $item = $this->plan($this->open('conversations.inbound_awaiting_reply:v1')->uid)['items'][0];

        $this->assertFalse($item['eligible']);
        $this->assertSame([], $item['actions']);
    }

    public function test_a_dismissed_finding_has_no_plan(): void
    {
        $this->actingAsOwner();
        $this->conversation([['incoming', 30]]);
        $row = $this->open('conversations.inbound_awaiting_reply:v1');

        $this->post(route('customer.workspaces.businesses.insights.dismiss', [$this->workspace->uid, $this->business->uid, $row->uid]));

        $this->assertNull($this->plan($row->uid));
        $this->getJson(route('customer.workspaces.businesses.insights.actions', [$this->workspace->uid, $this->business->uid, $row->uid]))->assertNotFound();
    }

    public function test_a_finding_needs_the_permission_of_the_module_it_quotes(): void
    {
        $this->document('signed', ['signed_at' => now()->subDays(20)], [[85000, -10]], 85000);
        $this->evaluateGrowth();
        $row = $this->growthOpportunities('payments.overdue_balance:v1')->first();
        $ids = [$this->workspace->uid, $this->business->uid];
        $customer = Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail();

        $this->authenticateAs($customer, ['business_advisor', 'payments_contracts', 'access_backend']);
        $this->assertContains('payments.overdue_balance:v1', array_column($this->getJson(route('customer.workspaces.businesses.insights.feed', $ids))->json('insights'), 'type'));

        // The permission is taken away: the same stored finding disappears everywhere.
        $this->authenticateAs($customer, ['business_advisor', 'access_backend']);
        $feed = $this->getJson(route('customer.workspaces.businesses.insights.feed', $ids))->assertOk();
        $this->assertNotContains('payments.overdue_balance:v1', array_column($feed->json('insights'), 'type'));
        $this->assertStringNotContainsString('$850', $feed->getContent());
        $this->getJson(route('customer.workspaces.businesses.insights.show', [...$ids, $row->uid]))->assertNotFound();
        $this->getJson(route('customer.workspaces.businesses.insights.actions', [...$ids, $row->uid]))->assertNotFound();
        $this->post(route('customer.workspaces.businesses.insights.dismiss', [...$ids, $row->uid]))->assertNotFound();
        $this->get(route('customer.workspaces.businesses.insights.index', $ids))->assertOk()->assertDontSee('$850');
    }

    public function test_an_unsubscribed_customer_is_listed_for_a_payment_but_offered_no_email(): void
    {
        $this->document('signed', ['signed_at' => now()->subDays(20)], [[85000, -10]], 85000);
        $contact = \App\Models\Contacts::query()->where('business_id', $this->business->id)->firstOrFail();
        app(\App\Library\Contacts\ContactEmailIdentity::class)->ensureField($contact->contactGroup);
        app(\App\Library\Contacts\ContactEmailIdentity::class)->save($contact, 'payer@example.test');
        $this->evaluateGrowth();
        $uid = $this->growthOpportunities('payments.overdue_balance:v1')->first()->uid;
        $this->authenticateAs(Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail(), ['business_advisor', 'payments_contracts', 'view_contact', 'access_backend']);

        $this->assertSame('send_email', $this->plan($uid)['items'][0]['actions'][0]['tool']);

        $contact->update(['status' => 'unsubscribe']);
        $item = $this->plan($uid)['items'][0];
        $this->assertFalse($item['eligible']);
        $this->assertSame([], $item['actions']);
    }

    public function test_each_payment_finding_lists_only_its_own_eligible_records(): void
    {
        $this->document('signed', ['title' => 'Late'], [[85000, -10]], 85000);
        $this->document('signed', ['title' => 'Coming up'], [[30000, 5]], 30000);
        $this->document('void', ['title' => 'Cancelled'], [[10000, -10]], 10000);
        $this->document('paid', ['title' => 'Settled'], [[10000, -10]], 10000);
        $this->authenticateAs(Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail(), ['business_advisor', 'payments_contracts', 'view_contact', 'access_backend']);
        $user = \App\Models\User::query()->findOrFail($this->business->customer_id);
        $titles = fn (string $type) => array_map(
            fn (array $i) => collect($i['detail'])->firstWhere('label', 'For')['value'],
            app(\App\Library\Insights\Actions\RecommendationActions::class)->plan($this->business, $user, $this->workspace->uid, $type, [])['items'],
        );

        $this->assertSame(['Late'], $titles('payments.overdue_balance:v1'));
        $this->assertSame(['Coming up'], $titles('documents.signed_unpaid:v1'));
        $this->assertSame([], $titles('payments.failed_payment:v1'));
    }

    public function test_every_rule_is_mapped_to_a_permission_or_deliberately_open(): void
    {
        foreach (\App\Library\Growth\GrowthRuleRegistry::all() as $type => $rule) {
            $module = $rule->definition()->sourceModule;
            $this->assertTrue(
                isset(\App\Library\Insights\FindingAccess::PERMISSION[$module]) || in_array($module, \App\Library\Insights\FindingAccess::OPEN, true),
                $type . ' reads the unmapped module ' . $module,
            );
        }

        $customer = Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail();
        $this->authenticateAs($customer, ['business_advisor', 'access_backend']);
        $hidden = app(\App\Library\Insights\FindingAccess::class)->hiddenTypes($this->business, (int) $this->business->customer_id);

        foreach (['leads.no_next_action:v1', 'events.without_payment:v1', 'payments.upcoming_due:v1', 'payments.overdue_balance:v1', 'responses.missed_calls:v1', 'events.rebook_last_year:v1'] as $type) {
            $this->assertContains($type, $hidden);
        }
    }

    public function test_findings_from_a_module_the_plan_dropped_are_not_listed(): void
    {
        \Illuminate\Support\Facades\DB::table('workspace_plan_features')->whereIn('feature_key', ['calendar', 'automations', 'conversations'])->delete();
        \Illuminate\Support\Facades\Cache::flush();
        $ineligible = app(\App\Library\Growth\GrowthOpportunityEligibility::class)->ineligibleTypes($this->business->fresh());

        foreach (['events.open_saturdays:v1', 'integrations.calendar_sync:v1', 'marketing.email_delivery_problems:v1', 'marketing.campaign_failed:v1'] as $type) {
            $this->assertContains($type, $ineligible);
        }

        $this->assertNotContains('events.missing_venue:v1', $ineligible);
    }

    public function test_open_date_findings_report_the_upcoming_window_not_the_past_one(): void
    {
        $method = new \ReflectionMethod(\App\Library\Insights\InsightFeed::class, 'dateRange');
        $o = new \App\Models\Opportunity();
        $o->evidence = [['retrieved_at' => '2027-03-01T12:00:00Z']];
        $feed = app(\App\Library\Insights\InsightFeed::class);

        $ahead = $method->invoke($feed, $o, ['window_days' => 30, 'dates' => ['2027-03-06']]);
        $this->assertSame(['from' => '2027-03-01', 'to' => '2027-03-31', 'label' => 'Next 30 days'], $ahead);

        $past = $method->invoke($feed, $o, ['window_days' => 30]);
        $this->assertSame(['from' => '2027-01-30', 'to' => '2027-03-01', 'label' => 'Last 30 days'], $past);
    }

    public function test_a_workflow_that_texts_and_emails_is_counted_once(): void
    {
        $db = \Illuminate\Support\Facades\DB::class;
        $business = $this->business;

        foreach (['One', 'Two'] as $name) {
            $workflow = $db::table('automation_workflows')->insertGetId(['uid' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $business->id, 'name' => $name, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
            $version = $db::table('automation_workflow_versions')->insertGetId(['uid' => (string) \Illuminate\Support\Str::uuid(), 'workflow_id' => $workflow, 'business_id' => $business->id, 'version_number' => 1, 'state' => 'published', 'definition' => '{}', 'trigger_type' => 'contact_created', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $db::table('automation_workflows')->where('id', $workflow)->update(['published_version_id' => $version]);

            foreach (['send_sms', 'send_email'] as $i => $node) {
                $db::table('automation_workflow_nodes')->insert(['version_id' => $version, 'business_id' => $business->id, 'node_key' => 'n' . $i, 'node_type' => $node, 'config' => '{}', 'created_at' => now()]);
            }
        }

        $reader = app(\App\Library\Growth\Signals\WorkflowSignalReader::class);
        $facts = new \App\Library\Growth\Signals\SignalFacts();
        (new \ReflectionMethod($reader, 'collect'))->invoke($reader, $business, \Carbon\CarbonImmutable::now(), $facts);
        $signals = (new \ReflectionProperty($facts, 'signals'))->getValue($facts);

        $this->assertSame(2, $signals['duplicate_sends'][0]['count']);
    }

    public function test_agency_health_ignores_findings_from_modules_the_client_lost(): void
    {
        \Illuminate\Support\Facades\DB::table('workspace_plan_features')->where('feature_key', 'calendar')->delete();
        \Illuminate\Support\Facades\Cache::flush();

        $rows = collect([(object) ['type' => 'events.open_saturdays:v1'], (object) ['type' => 'events.missing_venue:v1']]);
        $method = new \ReflectionMethod(\App\Library\Insights\AgencyOverview::class, 'eligible');
        $kept = $method->invoke(app(\App\Library\Insights\AgencyOverview::class), collect([$this->business->id => $rows]));

        $this->assertSame(['events.missing_venue:v1'], $kept->get($this->business->id)->pluck('type')->all());
    }

    public function test_hours_recorded_only_on_specific_dates_count_as_availability(): void
    {
        $location = (int) \Illuminate\Support\Facades\DB::table('business_locations')->where('business_id', $this->business->id)->value('id');
        $day = \Carbon\CarbonImmutable::now('UTC')->addDays(10)->startOfDay();
        \Illuminate\Support\Facades\DB::table('staff_availability_day_overrides')->insert([
            'business_location_id' => $location,
            'staff_user_id' => (int) $this->business->customer_id, 'local_date' => $day->toDateString(),
            'windows' => json_encode([['start' => '10:00', 'end' => '18:00']]), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $works = app(\App\Library\Insights\Events\StaffAvailability::class)->workingDays($this->business, $day->subDays(2), $day->addDays(2));

        $this->assertNotNull($works);
        $this->assertTrue($works($day));
        $this->assertFalse($works($day->addDay()));
    }

    public function test_a_date_blocked_in_a_connected_calendar_is_not_available(): void
    {
        $db = \Illuminate\Support\Facades\DB::class;
        $staff = (int) $this->business->customer_id;
        $location = (int) $db::table('business_locations')->where('business_id', $this->business->id)->value('id');
        $day = \Carbon\CarbonImmutable::now('UTC')->addDays(10)->startOfDay();
        $db::table('staff_availability_day_overrides')->insert([
            'business_location_id' => $location, 'staff_user_id' => $staff, 'local_date' => $day->toDateString(),
            'windows' => json_encode([['start' => '10:00', 'end' => '18:00']]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $connection = $db::table('external_calendar_connections')->insertGetId([
            'uid' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $staff, 'provider' => 'google', 'state' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $db::table('external_calendar_busy_blocks')->insert([
            'external_calendar_connection_id' => $connection, 'provider_event_id' => 'all-day',
            'start_at' => $day, 'end_at' => $day->addDay(), 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $availability = app(\App\Library\Insights\Events\StaffAvailability::class);

        $this->assertFalse($availability->workingDays($this->business, $day->subDay(), $day->addDay())($day));

        $db::table('external_calendar_connections')->where('id', $connection)->update(['state' => 'revoked']);
        $this->assertTrue($availability->workingDays($this->business, $day->subDay(), $day->addDay())($day));
    }
}
