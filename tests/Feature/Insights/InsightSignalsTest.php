<?php

namespace Tests\Feature\Insights;

use App\Library\Growth\GrowthRuleRegistry;
use App\Models\Opportunity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/** Seeded scenarios: each signal fires from real rows, and stays silent without them. */
class InsightSignalsTest extends TestCase
{
    use CreatesGrowthFixtures;
    use RefreshDatabase;
    use Concerns\CreatesInsightFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_insights.enabled' => true]);
        $this->setUpGrowthBusiness();
    }

    private function finding(string $key): ?Opportunity
    {
        return $this->growthOpportunities($key . ':v1')->first();
    }

    /** Time really moves: evidence may never be stamped in the future. */
    private function evaluateLater(int $hours = 1): array
    {
        $this->travel($hours)->hours();

        return $this->evaluateGrowth();
    }

    private function figures(string $key): array
    {
        return $this->finding($key)->evidence[0]['observed_value'];
    }

    public function test_disabled_adds_no_rules_and_no_findings(): void
    {
        config(['business_insights.enabled' => false]);
        $before = count(GrowthRuleRegistry::all());
        $this->missedCall('+15550009999');
        $this->evaluateGrowth();

        $this->assertNull($this->finding('responses.missed_calls'));
        config(['business_insights.enabled' => true]);
        $this->assertGreaterThan($before, count(GrowthRuleRegistry::all()));
    }

    public function test_every_signal_rule_evaluates_on_an_empty_business_without_failing_or_finding(): void
    {
        $result = $this->evaluateGrowth();

        $this->assertNotContains('failed_reader', $result['workers']);
        $this->assertNotContains('failed', $result['workers']);
        $this->assertSame(0, $this->growthOpportunities()->filter(fn ($o) => str_starts_with($o->type, 'responses.'))->count());
    }

    public function test_missed_call_is_reported_until_someone_follows_up(): void
    {
        $this->missedCall('+15550009999');
        $this->evaluateGrowth();

        $this->assertSame(1, $this->figures('responses.missed_calls')['count']);

        $this->outboundCall('+15550009999');
        $this->evaluateLater();

        $this->assertSame('stale', $this->finding('responses.missed_calls')->freshness->value);
    }

    public function test_slow_replies_need_a_minimum_sample(): void
    {
        foreach (range(1, 7) as $i) {
            $this->conversation([['incoming', 48 + $i], ['outgoing', 45 + $i]]);
        }
        $this->evaluateGrowth();
        $this->assertNull($this->finding('responses.slow_first_response'), 'seven replies is not enough to call it');

        $this->conversation([['incoming', 30], ['outgoing', 27]]);
        $this->evaluateLater();

        $this->assertSame(180, $this->figures('responses.slow_first_response')['median_minutes']);
    }

    public function test_overlapping_bookings_unrecorded_outcomes_and_money_before_the_date(): void
    {
        $first = $this->appointment(now()->addDays(3), 60);
        $this->appointment(now()->addDays(3)->addMinutes(30), 60, ['staff_user_id' => $first['staff_user_id'], 'booking_type_id' => $first['booking_type_id']]);
        $this->appointment(now()->subDays(5), 60);
        $this->document('sent', ['contact_id' => $first['contact_id'], 'sent_at' => now()->subDay()]);
        DB::table('business_documents')->update(['contact_id' => $first['contact_id']]);

        $this->evaluateGrowth();

        $this->assertSame(1, $this->figures('schedule.conflicts')['count']);
        $this->assertSame(1, $this->figures('schedule.outcome_missing')['count']);
        $this->assertSame(1, $this->figures('schedule.balance_due_before_booking')['count']);
    }

    public function test_upcoming_payments_exclude_late_and_far_off_items(): void
    {
        $this->document('signed', ['signed_at' => now()->subDay()], [[20000, 3, 'pending', 'deposit'], [30000, 40, 'pending', 'balance']]);
        $this->document('signed', ['signed_at' => now()->subDay()], [[99000, -3]]);

        $this->evaluateGrowth();

        $figures = $this->figures('payments.upcoming_due');
        $this->assertSame(1, $figures['count']);
        $this->assertSame(20000, $figures['value_minor']);
        $this->assertStringContainsString('not yet received', GrowthRuleRegistry::find('payments.upcoming_due:v1')->headline($figures));
    }

    public function test_potential_pipeline_value_is_labelled_and_mixed_currencies_report_no_figure(): void
    {
        $a = $this->unansweredDeal(200, 40000);
        $b = $this->unansweredDeal(200, 40000);
        DB::table('crm_opportunities')->whereIn('id', [$a->id, $b->id])->update(['contact_status' => 'in_contact']);
        $this->evaluateGrowth();

        $figures = $this->figures('leads.no_next_action');
        $this->assertSame(80000, $figures['value_minor']);
        $this->assertStringContainsString('not guaranteed', GrowthRuleRegistry::find('leads.no_next_action:v1')->headline($figures));

        DB::table('crm_opportunities')->where('id', $b->id)->update(['currency_code' => 'EUR']);
        $this->evaluateLater();

        $this->assertNull($this->figures('leads.no_next_action')['value_minor']);
    }

    public function test_traffic_drop_needs_two_full_periods_of_collection(): void
    {
        $property = $this->analyticsProperty(now()->subDays(20));
        $this->pageviews($property, 150, 40);
        $this->pageviews($property, 10, 5);
        $this->evaluateGrowth();
        $this->assertNull($this->finding('website.traffic_drop'));

        DB::table('website_analytics_properties')->where('id', $property)->update(['collection_started_at' => now()->subDays(70)]);
        $this->evaluateLater();

        $figures = $this->figures('website.traffic_drop');
        $this->assertSame([10, 150], [$figures['current'], $figures['previous']]);
    }

    public function test_a_revoked_connection_is_broken_but_a_disconnected_one_is_a_choice(): void
    {
        $this->googleConnection('disconnected');
        $this->evaluateGrowth();
        $this->assertNull($this->finding('integrations.broken'));

        DB::table('business_google_connections')->update(['state' => 'revoked']);
        $this->evaluateLater();

        $this->assertSame(['Google'], $this->figures('integrations.broken')['providers']);
    }

    public function test_missing_details_and_possible_duplicates_come_from_the_contact_fields(): void
    {
        $complete = $this->crmContact($this->business, ['FIRST_NAME' => 'Ada', 'EMAIL' => 'ada@example.test']);
        $this->crmContact($this->business, ['EMAIL' => 'ada@example.test']);
        $bare = $this->crmContact($this->business);
        $pipeline = $this->standardPipeline($this->business);
        $this->deal($this->business, $pipeline, $complete, 'Complete');
        $this->deal($this->business, $pipeline, $bare, 'Bare');

        $this->evaluateGrowth();

        $this->assertSame(1, $this->figures('leads.missing_information')['count']);
        $this->assertSame(1, $this->figures('leads.duplicate_contacts')['count']);
    }

    public function test_another_business_rows_never_count(): void
    {
        [$mine, $myWorkspace] = [$this->business, $this->workspace];
        [, $other] = $this->crmTenant();
        $this->business = $other;
        $this->missedCall('+15550009999');
        $this->business = $mine;
        $this->workspace = $myWorkspace;

        $this->evaluateGrowth();

        $this->assertNull($this->finding('responses.missed_calls'));
    }

    public function test_switching_off_after_findings_exist_hides_them_and_keeps_evaluating(): void
    {
        $this->missedCall('+15550009999');
        $this->unansweredDeal();
        $this->evaluateGrowth();
        $this->assertNotNull($this->finding('responses.missed_calls'));

        config(['business_insights.enabled' => false]);
        $this->travel(1)->hours();
        $result = $this->evaluateGrowth();
        $this->assertNotContains('failed', $result['workers']);

        $viewer = \App\Library\Growth\GrowthViewer::resolve(app(\App\Library\Workspace\LocationAccessGuard::class), (int) $this->business->customer_id, $this->business);
        $types = app(\App\Library\Growth\GrowthOpportunityReader::class)->base($this->business, $viewer)->pluck('type');

        $this->assertContains('crm.unanswered_new_leads:v1', $types);
        $this->assertNotContains('responses.missed_calls:v1', $types);
    }

    public function test_new_rules_do_not_move_the_growth_score(): void
    {
        $this->unansweredDeal();
        config(['business_insights.enabled' => false]);
        $without = $this->evaluateGrowth()['score'];
        config(['business_insights.enabled' => true]);
        $this->missedCall('+15550009999');
        $with = $this->evaluateLater(24)['score'];

        $this->assertSame($without->overall_score, $with->overall_score);
    }
}
