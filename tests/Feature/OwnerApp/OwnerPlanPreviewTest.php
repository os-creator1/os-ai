<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\PlatformSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

class OwnerPlanPreviewTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        $this->signIn();
    }

    private function subscribed(WorkspacePlanTier $tier)
    {
        $workspace = $this->subscribedWorkspace($tier)['workspace'];
        $this->sellableTier(WorkspacePlanTier::Core);
        $this->sellableTier(WorkspacePlanTier::Growth);

        return $workspace;
    }

    private function writes(): array
    {
        return array_values(array_filter($this->stripe->calls, fn ($c) => ! str_starts_with($c['method'], 'retrieve') && $c['method'] !== 'previewPriceChange'));
    }

    public function test_an_upgrade_shows_the_estimate_and_changes_nothing(): void
    {
        $workspace = $this->subscribed(WorkspacePlanTier::Core);
        $row = PlatformSubscription::query()->sole()->getAttributes();
        $writes = count($this->writes());

        $data = $this->ownerGet("accounts/{$workspace->uid}/plan-preview?tier=growth")->assertOk()->json('data');

        $this->assertFalse($data['applied']);
        $this->assertSame('upgrade', $data['kind']);
        $this->assertSame(2500, $data['immediate_charge']['amount_minor']);
        $this->assertNotNull($data['next_renewal_at']);
        $this->assertSame($writes, count($this->writes()), 'No Stripe write.');
        $this->assertSame($row, PlatformSubscription::query()->sole()->getAttributes());
    }

    public function test_a_downgrade_charges_nothing_now_and_asks_stripe_nothing(): void
    {
        $workspace = $this->subscribed(WorkspacePlanTier::Growth);
        $data = $this->ownerGet("accounts/{$workspace->uid}/plan-preview?tier=core")->assertOk()->json('data');

        $this->assertSame('downgrade', $data['kind']);
        $this->assertSame(0, $data['immediate_charge']['amount_minor']);
        $this->assertSame([], array_filter($this->stripe->calls, fn ($c) => $c['method'] === 'previewPriceChange'));
    }

    public function test_when_stripe_cannot_estimate_no_amount_is_invented(): void
    {
        $workspace = $this->subscribed(WorkspacePlanTier::Core);
        $this->stripe->preview = null;

        $data = $this->ownerGet("accounts/{$workspace->uid}/plan-preview?tier=growth")->assertOk()->json('data');

        $this->assertNull($data['immediate_charge']);
        $this->assertNull($data['proration']);
    }

    public function test_an_account_stripe_does_not_bill_is_refused(): void
    {
        [, , $workspace] = $this->trialAccount();
        $this->ownerGet("accounts/{$workspace->uid}/plan-preview?tier=growth")->assertStatus(422)->assertJsonPath('error.code', 'refused');
    }
}
