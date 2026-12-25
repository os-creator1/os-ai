<?php

namespace Tests\Feature\Insights;

use App\Library\Insights\Events\EventIntelligence;
use App\Library\Insights\InsightReportService;
use App\Library\Insights\Revenue\RevenueOpportunities;
use App\Library\Insights\WebsiteProbe;
use App\Models\Opportunity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/** The later checks: reviews, forms, pages, calendars, conversion, ads, events, lost revenue, late data. */
class InsightExpandedSignalsTest extends TestCase
{
    use CreatesGrowthFixtures;
    use RefreshDatabase;
    use Concerns\CreatesInsightFixtures;

    private const ALL = ['crm', 'calendar', 'conversations', 'documents', 'website', 'ads', 'ads.google', 'ads.meta', 'marketing', 'marketing.email', 'marketing.sms'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_insights.enabled' => true]);
        $this->setUpGrowthBusiness();
    }

    private function figures(string $key): ?array
    {
        return $this->growthOpportunities($key . ':v1')->first()?->evidence[0]['observed_value'];
    }

    private function wonDeal(array $attributes = []): int
    {
        $id = $this->unansweredDeal(24 * 40, $attributes['value_minor'] ?? 100000, $attributes['title'] ?? 'Wedding booth');
        $key = $id->id;
        DB::table('crm_opportunities')->where('id', $key)->update($attributes + [
            'status' => 'won', 'contact_status' => 'contacted', 'won_at' => now()->subDays(20),
        ]);

        return $key;
    }

    public function test_reviews_waiting_for_a_reply_come_from_the_publishing_queue(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ([['draft', 2], ['draft', 5], ['published', 4]] as [$status, $stars]) {
            DB::table('gbp_publish_items')->insert([
                'uid' => (string) Str::uuid(), 'business_id' => $this->business->id, 'business_google_location_id' => 1,
                'kind' => 'review_reply', 'status' => $status, 'source' => 'review', 'body' => 'Thank you',
                'review_resource_name' => 'accounts/1/locations/1/reviews/' . Str::random(8), 'review_rating' => $stars,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $facts = app(\App\Library\Growth\Signals\FeedbackSignalReader::class)
            ->read($this->business, CarbonImmutable::now(), app(\App\Library\Growth\GrowthThresholds::class));

        $this->assertSame(2, $facts->get('signals', [])['unanswered_reviews'][0]['count']);
        $this->assertSame(1, $facts->get('signals', [])['unanswered_reviews'][0]['low_rated']);
    }

    public function test_every_new_reader_runs_on_real_tables(): void
    {
        foreach (['Lead', 'Response', 'Schedule', 'Deadline', 'Traffic', 'Integration', 'Workflow', 'Profile', 'Feedback', 'Market', 'Outreach', 'AdSpend', 'Event'] as $name) {
            $reader = app("App\\Library\\Growth\\Signals\\{$name}SignalReader");
            $reader->read($this->business, CarbonImmutable::now(), app(\App\Library\Growth\GrowthThresholds::class));
        }

        $result = $this->evaluateGrowth();
        $this->assertNotContains('failed', $result['workers']);
    }

    public function test_a_conversion_fall_needs_a_real_sample_in_both_periods(): void
    {
        $close = function (string $status, int $daysAgo): void {
            $id = $this->unansweredDeal(24 * 200)->id;
            DB::table('crm_opportunities')->where('id', $id)->update([
                'status' => $status, 'contact_status' => 'contacted', $status . '_at' => now()->subDays($daysAgo),
            ]);
        };

        foreach (range(1, 20) as $i) {
            $close($i <= 12 ? 'won' : 'lost', 120);
        }
        foreach (range(1, 19) as $i) {
            $close($i <= 4 ? 'won' : 'lost', 30);
        }
        $this->evaluateGrowth();
        $this->assertNull($this->figures('sales.conversion_decline'), '19 decided deals is below the sample floor');

        $close('lost', 10);
        $this->travel(1)->hours();
        $this->evaluateGrowth();

        $figures = $this->figures('sales.conversion_decline');
        $this->assertSame(60, $figures['previous_percent']);
        $this->assertSame(20, $figures['current_percent']);
    }

    public function test_lost_revenue_counts_each_customer_once_and_never_adds_estimates_to_money_owed(): void
    {
        // One customer who owes money AND has an unanswered, stuck deal.
        $document = $this->document('signed', ['signed_at' => now()->subDays(20)], [[25000, -5, 'pending', 'deposit']]);
        $contact = DB::table('business_documents')->where('id', $document)->value('contact_id');
        $deal = $this->unansweredDeal(24 * 45, 90000);
        DB::table('crm_opportunities')->where('id', $deal->id)->update(['contact_id' => $contact]);
        // A second customer: an unanswered lead with no written value.
        $this->unansweredDeal(72, null, 'Corporate enquiry');
        // Enough valued bookings to estimate from.
        foreach (range(1, 5) as $i) {
            $this->wonDeal(['value_minor' => 80000]);
        }

        $result = app(RevenueOpportunities::class)->analyse($this->business, self::ALL);
        $categories = collect($result['categories'])->keyBy('key');

        $this->assertSame(1, $categories['overdue_deposit']['count']);
        $this->assertContains('Leads that never got a reply', $categories['overdue_deposit']['records'][0]['also']);
        $this->assertSame(1, $categories['unanswered_lead']['count'], 'the owing customer is not counted again');
        $this->assertSame(['USD' => 25000], $result['totals']['owed']);
        $this->assertSame(['USD' => 80000], $result['totals']['estimated']);
        $this->assertSame([], $result['totals']['potential']);
        $this->assertStringContainsString('5 bookings', implode(' ', $result['assumptions']));
    }

    public function test_lost_revenue_estimates_nothing_without_history_and_respects_sections(): void
    {
        $this->unansweredDeal(72, null);

        $result = app(RevenueOpportunities::class)->analyse($this->business, ['crm']);
        $this->assertSame('unknown', $result['categories'][0]['records'][0]['basis']);
        $this->assertNull($result['estimate']);
        $this->assertSame([], app(RevenueOpportunities::class)->analyse($this->business, ['calendar'])['categories']);
    }

    public function test_event_figures_appear_only_for_businesses_that_book_dates(): void
    {
        $events = app(EventIntelligence::class);
        $this->assertNull($events->analyse($this->business, self::ALL));

        foreach (range(1, 6) as $i) {
            $this->wonDeal(['title' => $i <= 4 ? 'Wedding booth' : 'Corporate conference', 'event_date' => now()->addDays($i * 3)->toDateString()]);
        }

        $result = $events->analyse($this->business, self::ALL);

        $this->assertSame(6, $result['upcoming']['count']);
        $this->assertNull($result['upcoming']['missing_venue'], 'no venue is recorded anywhere, so none is called missing');
        $this->assertNull($result['upcoming']['without_payment']);
        $this->assertFalse($result['open_dates']['availability_recorded'], 'an empty calendar is not availability');
        $this->assertSame(0, $result['open_dates']['open']);
        $this->worksSaturdays();
        $this->assertGreaterThan(0, $events->analyse($this->business, self::ALL)['open_dates']['open']);
        $this->assertSame(['wedding', 'corporate'], array_column($result['event_types']['types'], 'type'));
        $this->assertArrayHasKey('profit_by_package', $result['unavailable']);
    }

    public function test_open_event_dates_need_staff_who_can_work_them(): void
    {
        foreach (range(1, 6) as $i) {
            $this->wonDeal(['title' => 'Wedding booth', 'event_date' => now()->addDays(40 + $i)->toDateString()]);
        }

        $this->evaluateGrowth();
        $this->assertNull($this->growthOpportunities('events.open_saturdays:v1')->first());

        $this->worksSaturdays();
        $this->evaluateGrowth();
        $found = $this->growthOpportunities('events.open_saturdays:v1')->first();

        $this->assertNotNull($found);

        foreach ($found->evidence[0]['observed_value']['dates'] as $date) {
            $this->assertSame(6, CarbonImmutable::parse($date)->dayOfWeek);
        }
    }

    public function test_last_years_corporate_customer_is_listed_until_they_rebook(): void
    {
        $this->wonDeal(['title' => 'Corporate conference', 'event_date' => now()->subYear()->addDays(10)->toDateString()]);
        $contact = DB::table('crm_opportunities')->where('title', 'Corporate conference')->value('contact_id');
        $events = app(EventIntelligence::class);

        $this->assertCount(1, $events->rebookCandidates($this->business, CarbonImmutable::now()));

        $this->wonDeal(['title' => 'Corporate conference again', 'event_date' => now()->addDays(20)->toDateString(), 'contact_id' => $contact]);
        $this->assertCount(0, $events->rebookCandidates($this->business, CarbonImmutable::now()));
    }

    private function worksSaturdays(): void
    {
        DB::table('staff_availability_rules')->insert([
            'business_location_id' => $this->primaryLocation->id, 'staff_user_id' => (int) $this->business->customer_id, 'day_of_week' => 6,
            'start_time' => '09:00:00', 'end_time' => '22:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_website_probe_contacts_only_public_active_addresses(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $website = DB::table('websites')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_id' => $this->business->id, 'name' => 'Site', 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        foreach (['down.example.com', 'inside.example.com'] as $domain) {
            DB::table('website_domains')->insert([
                'uid' => (string) Str::uuid(), 'website_id' => $website, 'domain' => $domain, 'is_primary' => $domain === 'down.example.com' ? 1 : 1,
                'status' => 'active', 'verification_token' => Str::random(20), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        Http::fake(['down.example.com*' => Http::response('', 503)]);
        $probe = new WebsiteProbe(fn (string $host) => $host === 'inside.example.com' ? ['10.0.0.5'] : ['93.184.216.34']);

        $this->assertSame(1, $probe->run(CarbonImmutable::now()));
        $this->assertSame(1, $probe->run(CarbonImmutable::now()->addMinutes(15)));

        Http::assertSentCount(2);
        $this->assertSame(2, (int) DB::table('business_website_checks')->value('consecutive_failures'));
    }

    public function test_late_data_recalculates_a_stored_report_and_bumps_its_version(): void
    {
        $reports = app(InsightReportService::class);
        $this->travelTo(CarbonImmutable::parse('2026-03-10 15:00:00'));
        $report = $reports->ensure($this->business, InsightReportService::DAILY);
        $this->assertSame(1, $report->version);
        $this->assertFalse($reports->recalculate($this->business, $report), 'nothing changed');

        // A deal entered today but dated to yesterday.
        $deal = $this->unansweredDeal(1);
        DB::table('crm_opportunities')->where('id', $deal->id)->update(['created_at' => CarbonImmutable::parse('2026-03-09 18:00:00')]);
        $this->travel(21)->hours();

        $this->assertSame(1, $reports->refreshRecent($this->business));
        $report = $report->fresh();
        $this->assertSame(2, $report->version);
        $this->assertSame(1, $report->payload['current']['crm']['new_leads']);
        $this->assertContains('crm.new_leads', $report->revisions[0]['changed']);
    }

    public function test_custom_ranges_compare_with_the_previous_period_and_a_year_ago_only_when_recorded(): void
    {
        $reports = app(InsightReportService::class);
        $this->unansweredDeal(24 * 3);
        $range = $reports->range($this->business, CarbonImmutable::now()->subDays(7), CarbonImmutable::now());

        $this->assertSame(8, $range['days']);
        $this->assertArrayNotHasKey('year_ago', $range['payload']);

        DB::table('crm_opportunities')->update(['created_at' => now()->subYears(2)]);
        $this->assertArrayHasKey('year_ago', $reports->range($this->business, CarbonImmutable::now()->subDays(7), CarbonImmutable::now())['payload']);

        $this->expectException(\InvalidArgumentException::class);
        $reports->range($this->business, CarbonImmutable::now()->subDays(500), CarbonImmutable::now());
    }
}
