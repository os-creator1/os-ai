<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Entitlement\EntitlementManager;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Grants\TemporaryGrants;
use App\Library\OwnerApp\OwnerAppException;
use App\Models\User;

/** Complimentary access, permanent or for a number of days. Not offered while Stripe is billing the account. */
class ComplimentaryAction extends WorkspaceAction
{
    public function __construct(EntitlementManager $entitlements, private readonly TemporaryGrants $grants)
    {
        parent::__construct($entitlements);
    }

    public function key(): string
    {
        return 'owner_complimentary_access';
    }

    public function description(): string
    {
        return 'Grant or remove complimentary access';
    }

    public function rules(): array
    {
        return $this->baseRules() + [
            'op' => ['required', 'in:grant,revoke'],
            'days' => ['nullable', 'integer', 'between:1,365'],
            'tier' => ['nullable', 'in:core,growth,agency'],
        ];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $workspace = $this->workspace($args['workspace']);
        $summary = $this->summary($workspace);
        $grant = $args['op'] === 'grant';
        $days = $grant && isset($args['days']) ? (int) $args['days'] : null;
        $warnings = [];

        if ($grant && $this->liveSubscription($workspace) !== null) {
            throw new OwnerAppException('paid_subscription', 'Stripe is billing this account. Marking it complimentary would not stop '
                . 'the charges and would make the platform ignore its billing updates. Cancel in Stripe first, or grant temporary plan access.');
        }

        if ($grant && $summary->isComplimentary) {
            throw new OwnerAppException('refused', 'This account already has complimentary access.');
        }

        // Removed elsewhere but still recorded: its end date would later take away the new grant.
        if ($grant && $this->grants->hasActiveComplimentary($workspace->id)) {
            throw new OwnerAppException('refused', 'A temporary complimentary grant is still recorded. End it under Temporary access first.');
        }

        if (! $grant && ! $summary->isComplimentary) {
            throw new OwnerAppException('refused', 'This account does not have complimentary access.');
        }

        if (! $grant && $this->grants->hasActiveComplimentary($workspace->id)) {
            throw new OwnerAppException('refused', 'This is a temporary grant. End it under Temporary access instead.');
        }

        if ($summary->isAssigned && $summary->status?->value !== 'active') {
            throw new OwnerAppException('refused', 'This account is ' . $summary->status?->value . '. Restore it first.');
        }

        if ($grant && ! $summary->isAssigned && empty($args['tier'])) {
            throw new OwnerAppException('tier_required', 'This account has no plan yet. Choose which plan to give it.');
        }

        // A chosen plan the account is not on: change it too, or "complimentary Growth" would quietly give its own plan.
        $switch = $grant && $summary->isAssigned && ! empty($args['tier']) && $args['tier'] !== $summary->tier?->value;

        if ($switch && $days !== null) {
            throw new OwnerAppException('refused', 'For another plan for a number of days, use temporary plan access.');
        }

        if ($switch) {
            $warnings[] = 'The plan changes from ' . $summary->tierDisplayName . ' to ' . ucfirst($args['tier']) . '. Features only the current plan includes stop working.';
        }

        $lifecycle = $summary->trialEndsAt !== null || $summary->graceStartedAt !== null || $summary->lockedAt !== null;

        if ($grant && $lifecycle) {
            $warnings[] = 'The current trial, grace or lock is cleared so the account is usable.'
                . ($days !== null ? ' It is put back when the grant ends.' : '');
        }

        if (! $grant) {
            $warnings[] = 'The account keeps its plan and stays usable until billing is set up or its access is changed.';
        }

        $expires = $days === null ? null : now()->addDays($days)->startOfSecond();
        $plan = $summary->isAssigned && ! $switch ? $summary->tierDisplayName : ucfirst((string) ($args['tier'] ?? ''));

        return new ActionPlan(
            title: ($grant ? 'Grant' : 'Remove') . ' complimentary access for ' . $workspace->name,
            lines: array_values(array_filter([
                ['label' => 'Account', 'value' => $workspace->name],
                ['label' => 'Plan', 'value' => (string) $plan],
                $grant ? ['label' => 'Ends', 'value' => $expires === null ? 'No end date' : $this->date($expires)] : null,
                $this->accessNow($workspace),
                ['label' => 'Access after', 'value' => $grant
                    ? $plan . ', complimentary ' . ($expires === null ? 'with no end date.' : 'until ' . $this->date($expires) . ', then as it is today.')
                    : $plan . ', active and not complimentary.'],
                $grant ? ['label' => 'Revenue', 'value' => 'No subscription is collected from this account while it is complimentary.'] : null,
                $this->billingLine($workspace),
            ])),
            warnings: $warnings,
            state: $this->state($workspace),
            before: ['complimentary' => (bool) $summary->isComplimentary, 'trial_ends_at' => $summary->trialEndsAt?->format(DATE_ATOM),
                'locked_at' => $summary->lockedAt?->format(DATE_ATOM)],
            after: ['complimentary' => $grant, 'expires_at' => $expires?->toIso8601String()],
            subjectType: 'workspace',
            subjectRef: $workspace->uid,
            apply: function () use ($workspace, $summary, $grant, $switch, $lifecycle, $expires, $owner, $args): string {
                $actor = (int) $owner->id;

                if ($switch) {
                    $this->entitlements->changePlan($workspace, WorkspacePlanTier::from($args['tier']), $actor, $args['reason']);
                }

                if (! $grant) {
                    $this->entitlements->revokeComplimentaryStatus($workspace, $actor, $args['reason']);

                    return 'Complimentary access removed.';
                }

                if (! $summary->isAssigned) {
                    $this->entitlements->assignFirstPlan($workspace, WorkspacePlanTier::from($args['tier']), $actor, $args['reason'], isComplimentary: true);
                } else {
                    $this->entitlements->grantComplimentaryStatus($workspace, $actor, $args['reason']);

                    if ($lifecycle) {
                        $this->entitlements->recoverAccess($workspace, $actor, $args['reason']);
                    }
                }

                if ($expires !== null) {
                    $this->grants->record($workspace, TemporaryGrants::COMPLIMENTARY, 'Complimentary access', ['previous' => [
                        'assigned' => $summary->isAssigned,
                        'trial_ends_at' => $summary->trialEndsAt?->format(DATE_ATOM),
                        'grace' => $summary->graceStartedAt !== null,
                        'locked' => $summary->lockedAt !== null,
                    ]], $expires, $args['reason'], $actor);
                }

                return $expires === null ? 'Complimentary access granted.' : 'Complimentary access granted until ' . $this->date($expires) . '.';
            },
        );
    }
}
