<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Ai\Contracts\AiCompletionClient;
use App\Library\Ai\AiCompletionResult;
use App\Library\Ai\Providers\FakeAiCompletionClient;
use App\Library\OwnerApp\Actions\OwnerActionCatalog;
use App\Library\OwnerApp\Ai\OwnerRequestParser;
use App\Library\PlatformOwner\ServiceSwitches;
use App\Models\OwnerApp\OwnerTemporaryGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

class OwnerAssistantTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    private $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        Http::preventStrayRequests();
        // With PR #890 merged, proposals go through Grove's service; without it this setting does nothing.
        config(['grove.owner_actions_enabled' => true]);
        $this->signIn();
        $this->sellableTier(WorkspacePlanTier::Growth);
        [, , $this->workspace] = $this->trialAccount(3, WorkspacePlanTier::Core, 'Kaleb Booth Co');
    }

    private function ask(string $request, array $extra = []): array
    {
        return $this->ownerPost('ai/requests', ['request' => $request] + $extra)->assertOk()->json('data');
    }

    /** Confirm the preview the assistant returned, through whichever path it uses. */
    private function confirm(array $answer): void
    {
        $preview = $answer['preview'];

        if ($preview['requires_step_up']) {
            $this->stepUp();
        }

        if (isset($preview['proposal'])) {
            $this->ownerPost("ai/proposals/{$preview['proposal']['uid']}/confirm", ['token' => $preview['proposal']['token']])->assertOk();
        } else {
            $this->ownerPost("actions/{$preview['action']}/execute", ['args' => $answer['args'], 'fingerprint' => $preview['fingerprint'], 'idempotency_key' => (string) Str::uuid()])->assertOk();
        }
    }

    public function test_the_key_list_matches_the_catalog(): void
    {
        $this->assertEqualsCanonicalizing(OwnerActionCatalog::KEYS, app(OwnerActionCatalog::class)->keys());
    }

    public function test_the_eight_example_requests_are_read_without_a_model(): void
    {
        $parser = app(OwnerRequestParser::class);

        foreach ([
            'Give Kaleb 30 days of Growth.' => ['intent' => 'plan_access', 'account' => 'Kaleb', 'days' => 30, 'tier' => 'growth'],
            'Enable SEO for this business.' => ['intent' => 'module', 'target' => 'seo', 'state' => 'on', 'account' => null],
            'Show me everyone whose trial expires this week.' => ['intent' => 'trials_expiring', 'days' => 7],
            'Which clients haven’t logged in for 14 days?' => ['intent' => 'inactive', 'days' => 14],
            'Prepare an announcement for every Growth customer.' => ['intent' => 'announcement', 'tier' => 'growth'],
            'Show me our monthly revenue.' => ['intent' => 'revenue', 'range' => 'month'],
            'Show all failed automations today.' => ['intent' => 'failed_automations'],
            'Disable calling for this account.' => ['intent' => 'service', 'target' => 'calling', 'state' => 'off', 'account' => null],
        ] as $sentence => $expected) {
            $this->assertEquals($expected, array_intersect_key($parser->parse($sentence), $expected), $sentence);
        }
    }

    public function test_granting_days_is_previewed_and_only_applies_on_confirmation(): void
    {
        $answer = $this->ask('Give Kaleb 30 days of Growth.');

        $this->assertSame('owner_temporary_plan_access', $answer['preview']['action']);
        $this->assertTrue($answer['preview']['requires_step_up']);
        $this->assertSame(0, OwnerTemporaryGrant::query()->count());

        $this->confirm($answer);
        $this->assertSame(1, OwnerTemporaryGrant::query()->where('workspace_id', $this->workspace->id)->count());
    }

    public function test_this_account_means_the_one_on_screen_and_without_one_it_asks(): void
    {
        $this->assertNull($this->ask('Disable calling for this account.')['preview']);

        $answer = $this->ask('Disable calling for this account.', ['account' => $this->workspace->uid]);
        $this->assertFalse(ServiceSwitches::blocked((int) $this->workspace->id, 'calling'));
        $this->confirm($answer);
        $this->assertTrue(ServiceSwitches::blocked((int) $this->workspace->id, 'calling'));
    }

    public function test_it_never_guesses_between_two_accounts(): void
    {
        $this->trialAccount(3, WorkspacePlanTier::Core, 'Kaleb Events');
        $answer = $this->ask('Enable SEO for Kaleb');

        $this->assertNull($answer['preview']);
        $this->assertCount(2, $answer['results']['items']);
    }

    public function test_questions_are_answered_from_records(): void
    {
        $this->assertSame($this->workspace->uid, $this->ask('Show me everyone whose trial expires this week.')['results']['items'][0]['uid']);
        $this->assertStringContainsString('none', $this->ask('Which clients haven’t logged in for 14 days?')['reply']);
        $this->assertStringContainsString('No automation has failed', $this->ask('Show all failed automations today.')['reply']);
        $this->assertStringContainsString('not available', $this->ask('Show me our monthly revenue.')['reply']);

        $draft = $this->ask('Prepare an announcement for every Growth customer.');
        $this->assertSame(['kind' => 'tiers', 'tiers' => ['growth']], $draft['draft_announcement']['audience']);
        $this->assertDatabaseCount('platform_announcements', 0);
    }

    public function test_other_wording_goes_to_the_model_only_when_enabled_and_its_answer_is_checked(): void
    {
        config(['services.openai.active' => true, 'ai.platform.monthly_cap_microusd' => 20_000_000, 'ai.platform.interactive_share_bps' => 3000]);
        $fake = new FakeAiCompletionClient();
        $this->app->instance(AiCompletionClient::class, $fake);

        $this->assertNull($this->ask('Could Kaleb have a month on the middle plan')['preview']);
        $this->assertSame(0, $fake->callCount(), 'off by default');

        config(['owner.ai_enabled' => true]);
        $fake->setDefaultResult(AiCompletionResult::success(content: '{"intent":"plan_access","account":"Kaleb","days":30,"tier":"growth"}', providerModel: 'x', inputTokens: 10, outputTokens: 10));
        $answer = $this->ask('Could Kaleb have a month on the middle plan');

        $this->assertSame('owner_temporary_plan_access', $answer['preview']['action']);
        $sent = json_encode($fake->requests()[0]->messages);
        $this->assertStringNotContainsString('Booth', $sent, 'no records go to the model');

        $fake->setDefaultResult(AiCompletionResult::success(content: '{"intent":"delete_everything"}', providerModel: 'x', inputTokens: 10, outputTokens: 10));
        $this->assertNull($this->ask('Wipe it all')['preview']);
    }
}
