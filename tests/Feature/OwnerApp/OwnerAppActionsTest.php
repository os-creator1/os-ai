<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Entitlement\EntitlementManager;
use App\Models\OwnerApp\OwnerTemporaryGrant;
use App\Models\PlatformAdminAction;
use App\Models\PlatformSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

class OwnerAppActionsTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
    }

    private function decide($workspace, $business, PlatformFeature $feature): bool
    {
        app()->forgetScopedInstances();

        return app(EntitlementManager::class)->decide($workspace->fresh(), $business, $feature->value, (int) $workspace->owner_user_id)->allowed;
    }

    public function test_extending_a_trial_moves_its_end_and_audits_previous_and_new_values(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount(5);
        $before = $this->summary($workspace)->trialEndsAt;
        $calls = count($this->stripe->calls);

        $this->perform('owner_set_trial', ['workspace' => $workspace->uid, 'days' => 30, 'reason' => 'Kaleb asked for time.'])
            ->assertOk()->assertJsonPath('data.status', 'completed');

        $this->assertSame($before->getTimestamp() + 30 * 86400, $this->summary($workspace)->trialEndsAt->getTimestamp());
        $this->assertSame($calls, count($this->stripe->calls), 'No Stripe call is made.');
        $this->assertSame(0, PlatformSubscription::query()->count());

        $audit = PlatformAdminAction::query()->where('action', 'owner_app.owner_set_trial')->sole();
        $this->assertSame((int) $this->owner->id, (int) $audit->actor_user_id);
        $this->assertStringContainsString('trial_ends_at', json_encode($audit->getAttributes()));
    }

    public function test_shortening_and_dating_a_trial_and_refusing_a_past_end(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount(10);

        $this->perform('owner_set_trial', ['workspace' => $workspace->uid, 'days' => -4, 'reason' => 'Shorten it.'])->assertOk();
        $this->assertEqualsWithDelta(now()->addDays(6)->timestamp, $this->summary($workspace)->trialEndsAt->getTimestamp(), 5);

        $on = now()->addDays(20)->format('Y-m-d');
        $this->perform('owner_set_trial', ['workspace' => $workspace->uid, 'ends_on' => $on, 'reason' => 'Set a date.'])->assertOk();
        $this->assertSame($on, $this->summary($workspace)->trialEndsAt->format('Y-m-d'));

        $this->ownerPost('actions/owner_set_trial/preview', ['args' => ['workspace' => $workspace->uid, 'days' => -300, 'reason' => 'Too far.']])
            ->assertStatus(422)->assertJsonPath('error.code', 'refused');
    }

    public function test_a_paying_account_keeps_its_billing_untouched(): void
    {
        $this->signIn();
        $fixture = $this->subscribedWorkspace(WorkspacePlanTier::Core);
        $workspace = $fixture['workspace'];
        $calls = count($this->stripe->calls);
        $row = PlatformSubscription::query()->sole()->getAttributes();

        foreach ([
            ['owner_set_trial', ['days' => 30]],
            ['owner_complimentary_access', ['op' => 'grant', 'days' => 30]],
            ['owner_change_plan', ['tier' => 'growth']],
        ] as [$action, $args]) {
            $this->ownerPost("actions/{$action}/preview", ['args' => ['workspace' => $workspace->uid, 'reason' => 'Try it.'] + $args])
                ->assertStatus(422)->assertJsonPath('error.code', 'paid_subscription');
        }

        $this->sellableTier(WorkspacePlanTier::Growth);
        $preview = $this->preview('owner_temporary_plan_access', ['workspace' => $workspace->uid, 'tier' => 'growth', 'days' => 30, 'reason' => 'Trial Growth.']);
        $this->assertStringContainsString('stays exactly as it is', json_encode($preview['lines']));
        $this->perform('owner_temporary_plan_access', ['workspace' => $workspace->uid, 'tier' => 'growth', 'days' => 30, 'reason' => 'Trial Growth.'])->assertOk();

        $this->assertSame($calls, count($this->stripe->calls));
        $this->assertSame($row, PlatformSubscription::query()->sole()->getAttributes());
        $this->assertSame(WorkspacePlanTier::Core, $this->summary($workspace)->tier);
    }

    public function test_a_module_override_is_enforced_by_the_backend_and_ends_on_time(): void
    {
        $this->signIn();
        [, $business, $workspace] = $this->trialAccount(40);
        $this->assertFalse($this->decide($workspace, $business, PlatformFeature::SeoModule), 'Core has no SEO.');

        $this->perform('owner_set_module', ['workspace' => $workspace->uid, 'module' => 'seo', 'state' => 'enabled', 'days' => 14, 'reason' => 'Two week taste.'])->assertOk();
        $this->assertTrue($this->decide($workspace, $business, PlatformFeature::SeoModule));

        $this->ownerPost('actions/owner_set_module/preview', ['args' => ['workspace' => $workspace->uid, 'module' => 'seo', 'state' => 'disabled', 'reason' => 'Stack.']])
            ->assertStatus(422)->assertJsonPath('error.code', 'temporary_grant_active');

        $this->travel(15)->days();
        $this->artisan('owner-app:sweep')->assertSuccessful();
        $this->assertFalse($this->decide($workspace, $business, PlatformFeature::SeoModule));
        $this->assertSame(OwnerTemporaryGrant::EXPIRED, OwnerTemporaryGrant::query()->sole()->status);
        $this->assertDatabaseHas('platform_admin_actions', ['action' => 'owner_app.grant_expired']);
    }

    public function test_temporary_plan_access_never_overwrites_a_later_deliberate_change(): void
    {
        $this->signIn();
        [, $business, $workspace] = $this->trialAccount(40);
        $this->sellableTier(WorkspacePlanTier::Growth);
        $this->perform('owner_temporary_plan_access', ['workspace' => $workspace->uid, 'tier' => 'growth', 'days' => 7, 'reason' => 'Demo week.'])->assertOk();
        $this->assertTrue($this->decide($workspace, $business, PlatformFeature::SeoModule));

        app(EntitlementManager::class)->createOrChangeOverride($workspace, PlatformFeature::SeoModule,
            \App\Enums\Entitlement\WorkspaceEntitlementOverrideState::Deny, $this->platformAdminId(), 'Deliberate.');
        $this->travel(8)->days();
        $this->artisan('owner-app:sweep');

        $this->assertSame('deny', $this->summary($workspace)->overrides["seo_module"]->value);
        $this->assertArrayHasKey("seo_module", OwnerTemporaryGrant::query()->sole()->end_notes);
    }

    public function test_temporary_complimentary_access_restores_the_trial_it_replaced(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount(20);
        $trialEnd = $this->summary($workspace)->trialEndsAt->getTimestamp();

        $this->perform('owner_complimentary_access', ['workspace' => $workspace->uid, 'op' => 'grant', 'days' => 5, 'reason' => 'Apology.'])->assertOk();
        $summary = $this->summary($workspace);
        $this->assertTrue($summary->isComplimentary);
        $this->assertNull($summary->trialEndsAt);

        $this->travel(6)->days();
        $this->artisan('owner-app:sweep');

        $summary = $this->summary($workspace);
        $this->assertFalse($summary->isComplimentary);
        $this->assertSame($trialEnd, $summary->trialEndsAt->getTimestamp());
    }

    public function test_temporary_access_on_an_account_with_no_plan_does_not_become_permanent(): void
    {
        $this->signIn();
        $this->sellableTier(WorkspacePlanTier::Growth);
        $workspace = $this->unassignedWorkspace('No Plan Co')['workspace'];

        $this->perform('owner_complimentary_access', ['workspace' => $workspace->uid, 'op' => 'grant', 'days' => 5, 'tier' => 'growth', 'reason' => 'Onboarding help.'])->assertOk();
        $this->travel(6)->days();
        $this->artisan('owner-app:sweep');

        $summary = $this->summary($workspace);
        $this->assertFalse($summary->isComplimentary);
        $this->assertNotNull($summary->graceStartedAt);
    }

    public function test_ending_a_grant_early_from_the_app(): void
    {
        $this->signIn();
        [, $business, $workspace] = $this->trialAccount(40);
        $this->perform('owner_set_module', ['workspace' => $workspace->uid, 'module' => 'seo', 'state' => 'enabled', 'days' => 14, 'reason' => 'Taste.'])->assertOk();
        $grant = OwnerTemporaryGrant::query()->sole();

        $this->perform('owner_end_grant', ['grant' => $grant->uid, 'reason' => 'Done early.'])->assertOk();

        $this->assertFalse($this->decide($workspace, $business, PlatformFeature::SeoModule));
        $this->assertSame(OwnerTemporaryGrant::REVOKED, $grant->fresh()->status);
    }

    public function test_suspend_and_restore(): void
    {
        $this->signIn();
        [, $business, $workspace] = $this->trialAccount(40);

        $this->perform('owner_account_status', ['workspace' => $workspace->uid, 'op' => 'suspend', 'reason' => 'Abuse report.'])->assertOk();
        $this->assertSame('suspended', $this->summary($workspace)->status->value);
        $this->perform('owner_account_status', ['workspace' => $workspace->uid, 'op' => 'restore', 'reason' => 'Cleared.'])->assertOk();
        $this->assertSame('active', $this->summary($workspace)->status->value);
    }

    public function test_a_preview_goes_stale_when_the_account_changes(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount(5);
        $args = ['workspace' => $workspace->uid, 'days' => 3, 'reason' => 'Extend.'];
        $preview = $this->preview('owner_set_trial', $args);
        app(EntitlementManager::class)->startProviderConfirmedTrial($workspace, now()->addDays(60), $this->platformAdminId(), 'Elsewhere.');
        $this->stepUp();

        $this->ownerPost('actions/owner_set_trial/execute', ['args' => $args, 'fingerprint' => $preview['fingerprint'], 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('error.code', 'stale_preview');
        $this->assertSame(0, PlatformAdminAction::query()->where('action', 'owner_app.owner_set_trial')->count());
        $this->assertDatabaseCount('owner_action_receipts', 0);
    }

    public function test_a_repeated_confirmation_applies_once(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount(5);
        $args = ['workspace' => $workspace->uid, 'days' => 3, 'reason' => 'Extend.'];
        $preview = $this->preview('owner_set_trial', $args);
        $this->stepUp();
        $body = ['args' => $args, 'fingerprint' => $preview['fingerprint'], 'idempotency_key' => (string) Str::uuid()];

        $this->ownerPost('actions/owner_set_trial/execute', $body)->assertOk()->assertJsonPath('data.status', 'completed');
        $end = $this->summary($workspace)->trialEndsAt->getTimestamp();
        $this->ownerPost('actions/owner_set_trial/execute', $body)->assertOk()->assertJsonPath('data.status', 'replayed');

        $this->assertSame($end, $this->summary($workspace)->trialEndsAt->getTimestamp());
        $this->ownerPost('actions/owner_set_trial/execute', ['fingerprint' => str_repeat('0', 64)] + $body)->assertStatus(409);
    }

    public function test_unknown_actions_and_bad_input_are_refused(): void
    {
        $this->signIn();

        $this->ownerPost('actions/owner_run_sql/preview', ['args' => []])->assertStatus(404)->assertJsonPath('error.code', 'unknown_action');
        $this->ownerPost('actions/owner_set_trial/preview', ['args' => ['workspace' => (string) Str::uuid(), 'days' => 3, 'reason' => 'Nope.']])->assertStatus(404);
        $this->ownerPost('actions/owner_set_trial/preview', ['args' => ['days' => 3]])->assertStatus(422);
    }

    public function test_agency_assignment_needs_the_existing_platform_permission_or_primary_admin(): void
    {
        $this->signIn();
        [, , $client] = $this->trialAccount(10);
        [, , $agency] = $this->tenant(WorkspacePlanTier::Agency, 'North Agency', 'North Agency');
        $args = ['workspace' => $client->uid, 'op' => 'assign', 'agency' => $agency->uid, 'reason' => 'Signed with them.'];

        if ((int) $this->owner->id !== 1) {
            $this->ownerPost('actions/owner_agency_link/preview', ['args' => $args])->assertStatus(403);
        }
    }

    public function test_user_recovery_actions_never_target_administrators(): void
    {
        $this->signIn();
        $other = $this->makeAdmin(false);
        [$customer] = $this->trialAccount();

        $this->ownerPost('actions/owner_user_account/preview', ['args' => ['user' => $other->uid, 'op' => 'suspend', 'reason' => 'No.']])->assertStatus(404);
        $this->perform('owner_user_account', ['user' => $customer->user->uid, 'op' => 'suspend', 'reason' => 'Fraud.'])->assertOk();
        $this->assertFalse((bool) $customer->user->fresh()->status);
    }
}
