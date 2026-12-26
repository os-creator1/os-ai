<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\PlatformSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

/** Every drill-down adds up to the figure it was opened from, and the money matches the billing record. */
class OwnerRecordsTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        $this->signIn();
    }

    private function records(string $metric): array
    {
        return $this->ownerGet('records/' . $metric)->assertOk()->json('data');
    }

    public function test_recurring_revenue_is_the_sum_of_the_listed_subscriptions_at_their_agreed_price(): void
    {
        $fixture = $this->subscribedWorkspace(WorkspacePlanTier::Core);
        $subscription = PlatformSubscription::query()->sole();
        $overview = $this->ownerGet('overview')->assertOk()->json('data');

        $list = $this->records('mrr');

        $this->assertSame(1, $list['count']);
        $this->assertSame($overview['recurring']['active_subscriptions']['value'], $list['count']);
        $this->assertSame($overview['recurring']['mrr']['value'], $list['totals']);
        $this->assertSame($fixture['workspace']->uid, $list['items'][0]['account_uid']);
        // One month of the agreed price in minor units; a 28-day price is scaled up to a month.
        $agreed = (float) $subscription->price_snapshot * 100;
        $this->assertGreaterThanOrEqual($agreed, $list['items'][0]['value']);
        $this->assertLessThan($agreed * 1.1, $list['items'][0]['value']);
        $this->assertSame([$fixture['workspace']->uid], array_column($this->ownerGet('accounts?filter=paying')->assertOk()->json('data.items'), 'uid'));
    }

    public function test_revenue_and_failed_payments_list_the_recorded_invoices_of_the_period(): void
    {
        [, , $workspace] = $this->trialAccount(3);
        DB::table('platform_subscription_events')->count();
        foreach ([['in_1', 'paid', 4900, now()], ['in_2', 'paid', 100, now()], ['in_3', 'failed', 4900, now()], ['in_old', 'paid', 7777, now()->subYears(2)]] as [$id, $outcome, $amount, $at]) {
            DB::table('owner_platform_payments')->insert(['provider_invoice_id' => $id, 'outcome' => $outcome, 'workspace_id' => $workspace->id,
                'currency_code' => 'USD', 'amount_minor' => $amount, 'occurred_at' => $at]);
        }

        $this->assertSame(['USD' => 5000], $this->records('revenue')['totals']);
        $this->assertSame(1, $this->records('failed_payments')['count']);
    }

    public function test_registrations_match_the_tile_and_unknown_figures_have_no_list(): void
    {
        $this->trialAccount(3);
        $tile = $this->ownerGet('overview')->assertOk()->json('data.accounts.new_registrations.value');

        $this->assertSame($tile, $this->records('new_registrations')['count']);
        foreach (['ai_cost', 'sms_cost', 'call_cost', 'other_provider_cost', 'cancellations', 'past_due_mrr'] as $metric) {
            $this->assertSame(0, $this->records($metric)['count'], $metric);
        }
        $this->ownerGet('records/conversion_rate')->assertStatus(404);
    }
}
