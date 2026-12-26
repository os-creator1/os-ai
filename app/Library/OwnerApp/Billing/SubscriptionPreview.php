<?php

namespace App\Library\OwnerApp\Billing;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Entitlement\EntitlementManager;
use App\Exceptions\PlatformBilling\PlatformBillingException;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformBilling\PlatformStripeGateway;
use App\Models\PlatformSubscription;
use App\Models\Workspace;
use App\Models\WorkspacePlanCatalog;
use Illuminate\Support\Facades\DB;

/**
 * What moving a paying account to another plan WOULD do. Strictly read-only: nothing is changed at Stripe or locally,
 * and there is no "apply" here. It follows the same rules as a real change (PlatformSubscriptionManager): an upgrade is
 * prorated and charged at once, a downgrade waits for the end of the paid period and charges nothing.
 */
class SubscriptionPreview
{
    private const RANK = ['core' => 1, 'growth' => 2, 'agency' => 3];

    public function __construct(private readonly PlatformStripeGateway $gateway, private readonly EntitlementManager $entitlements)
    {
    }

    public function show(Workspace $workspace, WorkspacePlanTier $tier): array
    {
        $subscription = PlatformSubscription::query()->where('workspace_id', $workspace->id)->first();

        if ($subscription === null || $subscription->provider_subscription_id === null || $subscription->status->isTerminal()) {
            throw new OwnerAppException('refused', 'This account has no live Stripe subscription, so there is nothing to preview. Its plan can be changed directly.');
        }

        $current = WorkspacePlanCatalog::query()->findOrFail($subscription->workspace_plan_catalog_id);
        $target = WorkspacePlanCatalog::query()->where('tier', $tier->value)->where('is_active', true)
            ->orderByRaw('billing_cycle = ? desc', [(string) $subscription->billing_cycle_snapshot])->first();

        if ($target === null || $target->price === null || blank($target->provider_price_id)) {
            throw new OwnerAppException('refused', 'That plan has no Stripe price set up.');
        }

        if ((int) $target->id === (int) $current->id) {
            throw new OwnerAppException('refused', 'The account is already on that plan.');
        }

        if ((string) $target->billing_cycle !== (string) $subscription->billing_cycle_snapshot) {
            throw new OwnerAppException('refused', 'That plan is billed on a different cycle. A change would move the customer’s billing dates, which is not offered.');
        }

        $upgrade = (self::RANK[$target->tier->value] ?? 0) > (self::RANK[$current->tier->value] ?? 0);
        $warnings = [];

        if ($subscription->offer_redemption_id !== null) {
            $warnings[] = 'This customer has a private price. Changing plan ends it and moves them to the standard price.';
        }

        if ($subscription->cancel_at_period_end) {
            $warnings[] = 'The subscription is set to cancel at the end of the period.';
        }

        if ($subscription->status->value === 'past_due') {
            $warnings[] = 'A payment is past due.';
        }

        $immediate = null;
        $proration = null;
        $note = null;

        if ($upgrade) {
            try {
                $quote = $this->gateway->previewPriceChange((string) $subscription->provider_subscription_id, (string) $target->provider_price_id);
                $immediate = ['amount_minor' => $quote['amount_due_minor'], 'currency' => $quote['currency']];
                $proration = ['amount_minor' => $quote['proration_minor'], 'currency' => $quote['currency']];
                $note = 'Stripe’s estimate as of now. Taxes, credit balance and the exact moment of the change can move it.';
            } catch (PlatformBillingException) {
                $note = 'Stripe could not produce an estimate right now, so no amount is shown.';
            }
        } else {
            $immediate = ['amount_minor' => 0, 'currency' => $this->currencyOf($target)];
            $note = 'A downgrade is applied when the paid period ends, with no charge or credit now.';
        }

        $price = fn (WorkspacePlanCatalog $c, ?string $amount) => [
            'tier' => $c->tier->value, 'price' => $amount, 'currency' => $this->currencyOf($c), 'cycle' => (string) $c->billing_cycle,
        ];

        return [
            'applied' => false,
            'kind' => $upgrade ? 'upgrade' : 'downgrade',
            'current' => $price($current, $subscription->price_snapshot === null ? null : (string) $subscription->price_snapshot)
                + ['status' => $subscription->status->value, 'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String()],
            'proposed' => $price($target, (string) $target->price),
            'next_renewal_at' => $subscription->current_period_end?->toIso8601String(),
            'immediate_charge' => $immediate,
            'proration' => $proration,
            'note' => $note,
            'warnings' => $warnings,
            'alternative' => 'To give ' . ucfirst($target->tier->value) . ' features without touching billing, use temporary plan access on this account.',
        ];
    }

    private function currencyOf(WorkspacePlanCatalog $catalog): ?string
    {
        $code = DB::table('currencies')->where('id', $catalog->currency_id)->value('code');

        return $code === null ? null : strtoupper((string) $code);
    }
}
