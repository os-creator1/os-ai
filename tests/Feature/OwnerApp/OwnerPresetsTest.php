<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Entitlement\EntitlementManager;
use App\Models\OwnerApp\OwnerTemporaryGrant;
use App\Models\PlatformSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

/** The one-tap shortcuts: each is an ordinary previewed action, shown with access before and after. */
class OwnerPresetsTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        $this->signIn();
    }

    private function presets(): array
    {
        return collect($this->ownerGet('actions')->assertOk()->json('data.presets'))->keyBy('key')->all();
    }

    /** Previews and runs a shortcut exactly as the phone sends it. */
    private function run_(string $key, $workspace): array
    {
        $preset = $this->presets()[$key];
        $args = ['workspace' => $workspace->uid, 'reason' => $preset['label']] + $preset['args'] + $preset['defaults'];
        $preview = $this->preview($preset['action'], $args);
        $this->perform($preset['action'], $args)->assertOk();

        return $preview;
    }

    private function allows($workspace, $business, PlatformFeature $feature): bool
    {
        app()->forgetScopedInstances();

        return app(EntitlementManager::class)->decide($workspace->fresh(), $business, $feature->value, (int) $workspace->owner_user_id)->allowed;
    }

    public function test_the_configured_shortcuts_are_offered(): void
    {
        config(['owner.trial_preset_days' => [3, 10]]);

        $presets = $this->presets();

        $this->assertSame('Grant 3-day trial', $presets['trial_3']['label']);
        $this->assertArrayHasKey('trial_10', $presets);
        foreach (['extend_trial', 'comp_growth', 'comp_agency', 'temporary_seo', 'all_modules', 'standard'] as $key) {
            $this->assertArrayHasKey($key, $presets);
        }
    }

    public function test_a_trial_shortcut_shows_the_end_date_and_access_before_and_after_and_leaves_stripe_alone(): void
    {
        [, , $workspace] = $this->trialAccount(5);
        $calls = count($this->stripe->calls);

        $lines = collect($this->run_('trial_14', $workspace)['lines'])->pluck('value', 'label');

        $this->assertStringContainsString('trial until', $lines['Access now']);
        $this->assertStringContainsString($lines['New trial end'], $lines['Access after']);
        $this->assertStringContainsString('Nothing is charged', $lines['Billing']);
        $this->assertEqualsWithDelta(now()->addDays(19)->timestamp, $this->summary($workspace)->trialEndsAt->getTimestamp(), 5);
        $this->assertSame($calls, count($this->stripe->calls));
    }

    public function test_complimentary_growth_on_another_plan_changes_the_plan_and_says_so(): void
    {
        [, , $workspace] = $this->trialAccount(5);
        $this->sellableTier(WorkspacePlanTier::Growth);

        $preview = $this->run_('comp_growth', $workspace);

        $this->assertStringContainsString('The plan changes from', implode(' ', $preview['warnings']));
        $summary = $this->summary($workspace);
        $this->assertTrue($summary->isComplimentary);
        $this->assertSame(WorkspacePlanTier::Growth, $summary->tier);
        $this->assertSame(0, PlatformSubscription::query()->count());
    }

    public function test_enable_all_then_restore_standard_returns_the_account_to_its_plan(): void
    {
        [, $business, $workspace] = $this->trialAccount(5);
        $plan = $this->summary($workspace)->planFeatureKeys;
        $this->assertNotContains(PlatformFeature::SeoModule->value, $plan, 'the fixture plan must lack a module for this to prove anything');

        $this->run_('all_modules', $workspace);
        $this->assertTrue($this->allows($workspace, $business, PlatformFeature::SeoModule));

        $this->perform('owner_set_module', ['workspace' => $workspace->uid, 'module' => 'crm', 'state' => 'disabled', 'reason' => 'Block it.'])->assertOk();
        $this->run_('standard', $workspace);

        app()->forgetScopedInstances();
        $this->assertSame([], $this->summary($workspace)->overrides);
        $this->assertFalse($this->allows($workspace, $business, PlatformFeature::SeoModule));
    }

    public function test_a_permanent_save_of_the_same_access_survives_expiry(): void
    {
        [, $business, $workspace] = $this->trialAccount(5);
        $this->run_('temporary_seo', $workspace);
        $feature = PlatformFeature::SeoModule;
        $actor = (int) $this->owner->id;
        $grants = app(\App\Library\OwnerApp\Grants\TemporaryGrants::class);
        $grants->savePermanent($workspace, $feature, $actor, 'Keep SEO', fn () =>
            app(EntitlementManager::class)->createOrChangeOverride($workspace, $feature,
                \App\Enums\Entitlement\WorkspaceEntitlementOverrideState::Allow, $actor, 'Keep SEO'));
        $this->assertNotContains($feature->value, $grants->activeFeatureKeys($workspace->id));
        OwnerTemporaryGrant::query()->update(['expires_at' => now()->subMinute()]);
        $grants->expireDue();
        app()->forgetScopedInstances();
        $this->assertTrue($this->allows($workspace, $business, $feature));
    }

    public function test_restoring_standard_ends_temporary_access(): void
    {
        [, , $workspace] = $this->trialAccount(5);
        $this->run_('temporary_seo', $workspace);
        $this->assertSame(1, OwnerTemporaryGrant::query()->where('status', OwnerTemporaryGrant::ACTIVE)->count());

        $this->run_('standard', $workspace);

        app()->forgetScopedInstances();
        $this->assertSame([], $this->summary($workspace)->overrides);
        $this->assertSame(0, OwnerTemporaryGrant::query()->where('status', OwnerTemporaryGrant::ACTIVE)->count());
    }

    public function test_disabling_everything_at_once_is_refused(): void
    {
        [, , $workspace] = $this->trialAccount(5);

        $this->ownerPost('actions/owner_set_module/preview', ['args' => ['workspace' => $workspace->uid, 'module' => 'all', 'state' => 'disabled', 'reason' => 'No.']])
            ->assertStatus(422)->assertJsonPath('error.code', 'refused');
    }
}
