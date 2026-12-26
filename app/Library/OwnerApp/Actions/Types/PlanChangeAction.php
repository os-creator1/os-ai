<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\OwnerAppException;
use App\Models\User;

/** Change the assigned plan of an account Stripe is not billing. */
class PlanChangeAction extends WorkspaceAction
{
    public function key(): string
    {
        return 'owner_change_plan';
    }

    public function description(): string
    {
        return 'Change the assigned plan of an account that is not billed by Stripe';
    }

    public function rules(): array
    {
        return $this->baseRules() + ['tier' => ['required', 'in:core,growth,agency']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $workspace = $this->workspace($args['workspace']);
        $summary = $this->summary($workspace);

        if ($this->liveSubscription($workspace) !== null) {
            throw new OwnerAppException('paid_subscription', 'This account pays through Stripe. A plan change must go through its subscription; '
                . 'for extra access without billing changes, use temporary plan access.');
        }

        if (! $summary->isAssigned) {
            throw new OwnerAppException('refused', 'This account has no plan yet. Grant a trial or complimentary access.');
        }

        if ($summary->tier?->value === $args['tier']) {
            throw new OwnerAppException('refused', 'The account is already on that plan.');
        }

        return new ActionPlan(
            title: 'Change plan of ' . $workspace->name,
            lines: [
                ['label' => 'Account', 'value' => $workspace->name],
                ['label' => 'Current plan', 'value' => (string) $summary->tierDisplayName],
                ['label' => 'New plan', 'value' => ucfirst($args['tier'])],
                $this->billingLine($workspace),
            ],
            warnings: ['Features that only the current plan includes stop working immediately.'],
            state: $this->state($workspace),
            before: ['tier' => $summary->tier?->value],
            after: ['tier' => $args['tier']],
            subjectType: 'workspace',
            subjectRef: $workspace->uid,
            apply: function () use ($workspace, $owner, $args): string {
                $this->entitlements->changePlan($workspace, WorkspacePlanTier::from($args['tier']), (int) $owner->id, $args['reason']);

                return 'Plan changed to ' . ucfirst($args['tier']) . '.';
            },
        );
    }
}
