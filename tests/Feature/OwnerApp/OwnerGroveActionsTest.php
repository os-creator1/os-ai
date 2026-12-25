<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\OwnerApp\Actions\OwnerActionCatalog;
use App\Library\PlatformOwner\ServiceSwitches;
use App\Models\PlatformAdminAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

/**
 * The adapters against Grove's real owner-action service (PR #890). Skipped on a branch without it; the CI job that
 * merges the two branches fails if these are skipped.
 */
class OwnerGroveActionsTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    private const SERVICE = 'App\\Library\\Assistant\\Owner\\OwnerActionService';

    private $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(self::SERVICE)) {
            $this->markTestSkipped('PR #890 is not on this branch.');
        }

        $this->bootOwnerApp();
        config(['grove.owner_actions_enabled' => true]);
        $this->signIn();
        [, , $this->workspace] = $this->trialAccount(3, WorkspacePlanTier::Core, 'Kaleb Booth Co');
    }

    private function propose(): array
    {
        return $this->ownerPost('ai/requests', ['request' => 'Disable calling for this account.', 'account' => $this->workspace->uid])
            ->assertOk()->json('data.preview.proposal');
    }

    private function confirm(array $proposal, ?string $token = null)
    {
        return $this->ownerPost("ai/proposals/{$proposal['uid']}/confirm", ['token' => $token ?? $proposal['token']]);
    }

    public function test_every_action_is_in_groves_owner_registry(): void
    {
        $ids = array_column(app(self::SERVICE)->discover($this->owner), 'id');

        // Grove may ship owner actions of its own; all of the Owner app's must be among them.
        $this->assertSame([], array_values(array_diff(OwnerActionCatalog::KEYS, $ids)));
    }

    public function test_a_proposal_needs_the_password_runs_once_and_is_audited(): void
    {
        $proposal = $this->propose();

        $this->confirm($proposal)->assertStatus(403)->assertJsonPath('error.code', 'step_up_required');
        $this->assertFalse(ServiceSwitches::blocked((int) $this->workspace->id, 'calling'));

        $this->stepUp();
        $this->confirm($proposal, str_repeat('0', 64))->assertStatus(409);
        $this->confirm($proposal)->assertOk();
        $this->assertTrue(ServiceSwitches::blocked((int) $this->workspace->id, 'calling'));
        $this->confirm($proposal)->assertOk();
        $this->assertSame(1, PlatformAdminAction::query()->where('action', 'owner_app.owner_set_service')->count());
    }

    public function test_a_change_in_the_meantime_makes_the_proposal_stale(): void
    {
        $proposal = $this->propose();
        ServiceSwitches::block((int) $this->workspace->id, 'calling', now()->addDay(), (int) $this->owner->id, 'Meanwhile.');
        $this->stepUp();

        $this->confirm($proposal)->assertStatus(409)->assertJsonPath('error.code', 'stale_preview');
    }

    public function test_confirming_outside_an_owner_app_request_does_nothing(): void
    {
        $proposal = $this->propose();
        $service = app(self::SERVICE);
        request()->attributes->remove('owner_device');

        $result = $service->confirm($this->owner, $proposal['uid'], $proposal['token']);

        $this->assertSame('failed', $result->status);
        $this->assertFalse(ServiceSwitches::blocked((int) $this->workspace->id, 'calling'));
    }
}
