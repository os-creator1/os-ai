<?php

namespace Tests\Feature\GuidedSetup;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

/**
 * The integration with Grove AI (PR #890). Skipped until that contract is in the codebase; it was run against that
 * PR's head before this was opened.
 */
class GuidedSetupAssistantContractTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        // Providers register before a test can set config, so the flag comes from the environment.
        putenv('GUIDED_SETUP_ENABLED=true');
        $_ENV['GUIDED_SETUP_ENABLED'] = $_SERVER['GUIDED_SETUP_ENABLED'] = 'true';

        parent::setUp();

        if (! interface_exists(\App\Library\Assistant\Modules\AssistantToolProvider::class)) {
            $this->markTestSkipped('The Grove AI module contract is not in this codebase yet.');
        }

        $this->bootGuidedSetup();
    }

    protected function tearDown(): void
    {
        putenv('GUIDED_SETUP_ENABLED');
        unset($_ENV['GUIDED_SETUP_ENABLED'], $_SERVER['GUIDED_SETUP_ENABLED']);

        parent::tearDown();
    }

    public function test_grove_can_read_unfinished_setup_and_recommend_finishing_it(): void
    {
        [$customer, $business, $workspace] = $this->owner();
        $session = $this->startSetup($business->uid);

        $registry = app(\App\Library\Assistant\AssistantToolRegistry::class);
        $context = app(\App\Library\Assistant\AssistantContextFactory::class)->make($workspace->fresh(), $business->fresh(), $customer->user->fresh());

        $tool = $registry->read('onboarding_status');
        $this->assertNotNull($tool);
        $this->assertTrue($tool->available($context));
        $result = $tool->read($context, []);
        $this->assertSame('Finish setting up your business', $result->data['unfinished'][0]['title']);
        $this->assertSame(route('customer.guided-setup.show', ['session' => $session->uid]), $result->links[0]['url']);

        $insights = collect(app()->tagged(\App\Library\Assistant\Insights\InsightProvider::TAG))
            ->flatMap(fn ($provider) => $provider->insights($context));
        $this->assertNotNull($insights->firstWhere('id', 'guided_setup.build'));
    }
}
