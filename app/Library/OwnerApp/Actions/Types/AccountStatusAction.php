<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Enums\Entitlement\WorkspacePlanAssignmentStatus as Status;
use App\Library\Entitlement\EntitlementManager;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformOwner\PlatformOwnerAccountActions;
use App\Models\User;

/** Suspend an account, lift a suspension, or clear a grace period / lock. */
class AccountStatusAction extends WorkspaceAction
{
    public function __construct(EntitlementManager $entitlements, private readonly PlatformOwnerAccountActions $accounts)
    {
        parent::__construct($entitlements);
    }

    public function key(): string
    {
        return 'owner_account_status';
    }

    public function description(): string
    {
        return 'Suspend, restore or unlock an account';
    }

    public function rules(): array
    {
        return $this->baseRules() + ['op' => ['required', 'in:suspend,restore,unlock']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $workspace = $this->workspace($args['workspace']);
        $summary = $this->summary($workspace);
        $op = $args['op'];

        if (! $summary->isAssigned) {
            throw new OwnerAppException('refused', 'This account has no plan, so it has no status to change. Suspend the user instead.');
        }

        $status = $summary->status;
        $allowed = match ($op) {
            'suspend' => $status !== Status::Suspended,
            'restore' => $status !== Status::Active,
            'unlock' => $status === Status::Active && ($summary->lockedAt !== null || $summary->graceStartedAt !== null),
        };

        if (! $allowed) {
            throw new OwnerAppException('refused', match ($op) {
                'suspend' => 'The account is already suspended.',
                'restore' => 'The account is not suspended.',
                'unlock' => 'The account is not in grace or locked.',
            });
        }

        $title = ['suspend' => 'Suspend ', 'restore' => 'Restore ', 'unlock' => 'Unlock '][$op] . $workspace->name;

        return new ActionPlan(
            title: $title,
            lines: [
                ['label' => 'Account', 'value' => $workspace->name],
                ['label' => 'Current status', 'value' => $status->value . ($summary->lockedAt ? ' (locked)' : ($summary->graceStartedAt ? ' (grace)' : ''))],
                $this->billingLine($workspace),
            ],
            warnings: $op === 'suspend'
                ? array_values(array_filter(['Everyone on this account loses access immediately.',
                    $this->liveSubscription($workspace) ? 'Stripe keeps billing: suspending does not cancel the subscription.' : null]))
                : [],
            state: $this->state($workspace),
            before: ['status' => $status->value, 'locked_at' => $summary->lockedAt?->format(DATE_ATOM)],
            after: ['status' => $op === 'suspend' ? 'suspended' : 'active'],
            subjectType: 'workspace',
            subjectRef: $workspace->uid,
            apply: function () use ($workspace, $owner, $args, $op): string {
                if ($op === 'unlock') {
                    $this->accounts->restoreAccess((int) $workspace->id, (int) $owner->id, $args['reason']);

                    return 'Access restored.';
                }

                $this->entitlements->changePlanStatus($workspace, $op === 'suspend' ? Status::Suspended : Status::Active, (int) $owner->id, $args['reason']);

                return $op === 'suspend' ? 'Account suspended.' : 'Account restored.';
            },
        );
    }
}
