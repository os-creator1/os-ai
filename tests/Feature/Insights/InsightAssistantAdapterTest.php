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

        config(['grove.api_enabled' => true]);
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
        $this->assertNull($items[0]['action']);

        config(['business_insights.enabled' => false]);
        foreach ($this->getJson($url)->assertOk()->json('recommendations') as $item) {
            $this->assertStringStartsWith('growth:', $item['id']);
        }
    }
}
