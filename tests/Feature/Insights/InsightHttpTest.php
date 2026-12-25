<?php

namespace Tests\Feature\Insights;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\Workspace\LocationAccessScope;
use App\Enums\Workspace\WorkspaceBusinessAccessScope;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Models\BusinessInsightPreference;
use App\Models\Customer;
use App\Repositories\Contracts\WorkspaceMembershipLocationRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/** The API and page: gates, tenant isolation, Location limits, lifecycle and ranking. */
class InsightHttpTest extends TestCase
{
    use CreatesGrowthFixtures;
    use RefreshDatabase;
    use Concerns\CreatesInsightFixtures;

    private Customer $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_insights.enabled' => true, 'opportunity.enabled' => true]);
        [$this->owner, $this->business, $this->workspace] = $this->crmTenant();
        $this->primaryLocation = $this->growthLocation();
    }

    private function url(string $name, array $extra = []): string
    {
        return route('customer.workspaces.businesses.insights.' . $name, array_merge([$this->workspace->uid, $this->business->uid], $extra));
    }

    private function asOwner(): void
    {
        $this->authenticateAs($this->owner, ['business_advisor', 'view_contact', 'chat_box']);
    }

    private function seedProblems(): void
    {
        $this->unansweredDeal(48, 70000, 'Main deal');
        $this->missedCall('+15550009999');
        $this->evaluateGrowth();
    }

    public function test_every_route_is_a_404_while_the_flag_is_off(): void
    {
        config(['business_insights.enabled' => false]);
        $this->asOwner();

        foreach (['index', 'feed', 'briefing'] as $name) {
            $this->get($this->url($name))->assertNotFound();
        }
        $this->get($this->url('report', ['weekly']))->assertNotFound();
        $this->post($this->url('preferences'))->assertNotFound();
        $this->post($this->url('dismiss', ['nope']))->assertNotFound();
    }

    public function test_the_feed_carries_the_full_insight_structure_and_the_page_renders(): void
    {
        $this->seedProblems();
        $this->asOwner();

        $feed = $this->getJson($this->url('feed'))->assertOk()->json();
        $this->assertGreaterThanOrEqual(2, $feed['total']);

        foreach (['id', 'title', 'explanation', 'evidence', 'date_range', 'baseline', 'impact', 'confidence', 'urgency', 'severity', 'affected_count', 'action', 'controls'] as $key) {
            $this->assertArrayHasKey($key, $feed['insights'][0]);
        }
        $this->assertStringStartsWith('insight_', collect($feed['insights'])->firstWhere('type', 'responses.missed_calls:v1')['action']['registry_key']);

        $this->getJson($this->url('show', [$feed['insights'][0]['id']]))->assertOk()->assertJsonStructure(['affected_records']);
        $this->get($this->url('index'))->assertOk()->assertSee($feed['insights'][0]['headline']);
    }

    public function test_the_feed_limits_and_ranks(): void
    {
        $this->seedProblems();
        $this->asOwner();

        $one = $this->getJson($this->url('feed', ['limit' => 1]))->assertOk()->json();
        $this->assertCount(1, $one['insights']);

        $all = $this->getJson($this->url('feed', ['limit' => 50]))->json('insights');
        $ranks = array_column($all, 'rank');
        $sorted = $ranks;
        rsort($sorted);
        $this->assertSame($sorted, $ranks);
        $this->getJson($this->url('feed', ['limit' => 500]))->assertStatus(422);
    }

    public function test_preferences_hide_a_category_for_that_person_only(): void
    {
        $this->seedProblems();
        $this->asOwner();
        $category = $this->getJson($this->url('feed'))->json('insights.0.category');

        $this->postJson($this->url('preferences'), ['muted_categories' => [$category]])->assertOk();

        $this->assertNotContains($category, array_column($this->getJson($this->url('feed', ['limit' => 50]))->json('insights'), 'category'));
        $this->assertSame(1, BusinessInsightPreference::query()->count());
        $this->postJson($this->url('preferences'), ['muted_categories' => ['nonsense']])->assertStatus(422);
    }

    public function test_dismiss_snooze_and_resolve_use_the_engine_lifecycle(): void
    {
        $this->seedProblems();
        $this->asOwner();
        $ids = array_column($this->getJson($this->url('feed', ['limit' => 50]))->json('insights'), 'id');

        $this->postJson($this->url('snooze', [$ids[0]]), ['days' => 2])->assertStatus(422);
        $this->postJson($this->url('snooze', [$ids[0]]), ['days' => 7])->assertOk();
        $this->postJson($this->url('resolve', [$ids[1]]))->assertOk();

        $left = array_column($this->getJson($this->url('feed', ['limit' => 50]))->json('insights'), 'id');
        $this->assertNotContains($ids[0], $left);
        $this->assertNotContains($ids[1], $left);
        $this->assertDatabaseHas('opportunities', ['uid' => $ids[1], 'status' => 'dismissed']);
    }

    public function test_another_tenant_gets_nothing(): void
    {
        $this->seedProblems();
        $this->asOwner();
        $mine = $this->getJson($this->url('feed'))->json('insights.0.id');

        [$stranger, $theirBusiness, $theirWorkspace] = $this->crmTenant('Other Co', 'Other WS');
        $this->authenticateAs($stranger, ['business_advisor']);

        $this->get($this->url('feed'))->assertNotFound();
        $this->get($this->url('index'))->assertNotFound();
        $this->postJson($this->url('dismiss', [$mine]))->assertNotFound();

        // Their own surface never resolves my insight by uid.
        $theirs = fn (string $name) => route('customer.workspaces.businesses.insights.' . $name, [$theirWorkspace->uid, $theirBusiness->uid, $mine]);
        $this->getJson($theirs('show'))->assertNotFound();
        $this->postJson($theirs('dismiss'))->assertNotFound();
        $this->assertDatabaseHas('opportunities', ['uid' => $mine, 'status' => 'open']);
    }

    public function test_it_needs_the_advisor_capability_and_the_plan_feature(): void
    {
        $this->authenticateAs($this->owner, ['view_contact']);
        $this->get($this->url('feed'))->assertStatus(401);

        [$core, $business, $workspace] = $this->tenant(WorkspacePlanTier::Core, 'Core Co', 'Core WS');
        DB::table('workspace_plan_features')->where('feature_key', 'ai_coo_basic')->delete();
        Cache::flush();
        $this->authenticateAs($core, ['business_advisor']);
        $this->get(route('customer.workspaces.businesses.insights.index', [$workspace->uid, $business->uid]))->assertNotFound();
    }

    public function test_a_location_restricted_person_gets_no_business_wide_figures(): void
    {
        $second = $this->secondLocation('Second site');
        $this->unansweredDeal(48, 70000, 'Main deal');
        $this->unansweredDeal(50, 20000, 'Other deal', $second->id);
        $this->evaluateGrowth();

        $staff = $this->createCustomer();
        $membership = $this->member($this->workspace, $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::All);
        $membership->forceFill(['location_access_scope' => LocationAccessScope::Selected])->save();
        app(WorkspaceMembershipLocationRepository::class)->assign($membership, $second);
        $this->authenticateAs($staff, ['business_advisor']);

        $this->get($this->url('report', ['weekly']))->assertNotFound();
        $this->assertSame([], $this->getJson($this->url('briefing'))->assertOk()->json('lines'));

        $insights = $this->getJson($this->url('feed', ['limit' => 50]))->assertOk()->json('insights');
        foreach ($insights as $insight) {
            $this->assertNotSame('Main Street', $insight['location']);
        }
        $this->get($this->url('index'))->assertOk();
    }
}
