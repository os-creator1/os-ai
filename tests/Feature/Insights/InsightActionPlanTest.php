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
}
