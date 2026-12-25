<?php

namespace Tests\Feature\Insights;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/**
 * Against the real AI engine contract. Skipped until that code is in this
 * branch (os-creator1/os-ai PR #890).
 */
class InsightAssistantAdapterTest extends TestCase
{
    use CreatesGrowthFixtures;
    use RefreshDatabase;
    use Concerns\CreatesInsightFixtures;

    private const ROUTE = 'customer.workspaces.businesses.grove.recommendations';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Route::has(self::ROUTE)) {
            $this->markTestSkipped('The AI engine recommendations API is not in this branch yet.');
        }

        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*'], 'business_insights.enabled' => true]);
        $this->setUpGrowthBusiness();
    }

    public function test_the_engine_reports_our_findings_once_and_only_while_enabled(): void
    {
        config(['business_insights.enabled' => true]);
        $this->missedCall('+15550009999');
        $this->evaluateGrowth();
        $owner = \App\Models\Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail();
        $this->authenticateAs($owner);
        $url = route(self::ROUTE, [$this->workspace->uid, $this->business->uid]);

        $items = $this->getJson($url)->assertOk()->json('recommendations');
        $titles = array_column($items, 'title');
        $this->assertContains('Missed calls with no follow-up', $titles);
        $this->assertSame(array_values(array_unique($titles)), $titles);

        config(['business_insights.enabled' => false]);
        foreach ($this->getJson($url)->assertOk()->json('recommendations') as $item) {
            $this->assertStringStartsWith('growth:', $item['id']);
        }
    }

    public function test_recommendation_buttons_preview_first_and_change_nothing_until_confirmed(): void
    {
        $this->actAsOwner();
        $this->overduePayment();
        $this->evaluateGrowth();
        $ids = [$this->workspace->uid, $this->business->uid];

        $insights = $this->getJson(route('customer.workspaces.businesses.insights.feed', $ids))->assertOk()->json('insights');
        $insight = collect($insights)->firstWhere('type', 'payments.overdue_balance:v1');
        $this->assertSame('prepare_payment_reminders', $insight['action']['proposal']['tool']);

        $sent = \Illuminate\Support\Facades\DB::table('business_documents')->get()->toJson();
        $proposal = $this->postJson(route('customer.workspaces.businesses.grove.actions.prepare', $ids), [
            'tool' => 'prepare_payment_reminders', 'args' => (object) [], 'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertStatus(201)->json('proposal');

        $this->assertSame('1 payment reminder', $proposal['preview']['title']);

        $done = $this->postJson(route('customer.workspaces.businesses.grove.actions.confirm', [...$ids, $proposal['uid']]), ['confirmation_token' => $proposal['confirmation_token']]);
        $this->assertSame('handed_off', $done->assertOk()->json('state'), $done->getContent());
        $this->assertSame($sent, \Illuminate\Support\Facades\DB::table('business_documents')->get()->toJson());
    }

    public function test_no_button_is_offered_for_a_tool_the_engine_would_refuse(): void
    {
        $this->actAsOwner();
        $this->overduePayment();
        $this->evaluateGrowth();
        $ids = [$this->workspace->uid, $this->business->uid];
        // New engine tools stay off until their module is rolled out.
        config(['grove.enabled_modules' => []]);

        $insights = $this->getJson(route('customer.workspaces.businesses.insights.feed', $ids))->assertOk()->json('insights');
        $insight = collect($insights)->firstWhere('type', 'payments.overdue_balance:v1');

        $this->assertNull($insight['action']['proposal']);
        $this->assertNotEmpty($insight['action']['url']);
        $this->get(route('customer.workspaces.businesses.insights.index', $ids))->assertOk()->assertDontSee('data-bi-prepare="', false);
    }

    public function test_every_proposed_tool_and_arguments_are_accepted_by_the_engine(): void
    {
        $this->actAsOwner();
        $ids = [$this->workspace->uid, $this->business->uid];
        $actions = app(\App\Library\Insights\InsightActions::class);
        $seen = 0;

        foreach (['automations.missing_followup:v1' => [], 'schedule.availability_gaps:v1' => ['dates' => [now()->addWeek()->toDateString()]]] as $type => $evidence) {
            $wanted = $actions->for($this->business, (int) $this->business->customer_id, $type, $evidence);

            if ($wanted === null) {
                continue;
            }

            $seen++;
            $response = $this->postJson(route('customer.workspaces.businesses.grove.actions.prepare', $ids), [
                'tool' => $wanted['tool'], 'args' => (object) $wanted['args'], 'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
            ]);
            $this->assertSame(201, $response->status(), $type . ': ' . $response->getContent());
        }

        $this->assertSame(2, $seen);
    }

    public function test_the_ai_home_panel_gets_the_fields_it_draws(): void
    {
        $this->actAsOwner();
        $this->overduePayment();
        $this->evaluateGrowth();
        $ids = [$this->workspace->uid, $this->business->uid];

        $item = $this->getJson(route('customer.workspaces.businesses.insights.feed', $ids) . '?limit=5')->assertOk()->json('insights.0');

        foreach (['id', 'title', 'headline', 'explanation', 'category_label', 'urgency', 'severity', 'evidence.summary', 'date_range.label', 'impact.assumption', 'impact.expected', 'confidence', 'detail_url', 'action.label'] as $path) {
            $this->assertNotNull(data_get($item, $path), $path);
        }

        $this->assertNotEmpty($this->getJson(route('customer.workspaces.businesses.insights.briefing', $ids))->assertOk()->json('lines'));
    }

    private function overduePayment(): void
    {
        $this->document('signed', ['signed_at' => now()->subDays(20)], [[85000, -10]], 85000);
        // Unsigned: no payment is owed yet, so it must not be listed.
        $this->document('sent', ['title' => 'Unsigned quote'], [[40000, -5]], 40000);
    }

    private function actAsOwner(): void
    {
        $this->authenticateAs(\App\Models\Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail());
    }
}
