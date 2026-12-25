<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\OwnerAppException;
use App\Models\User;
use Carbon\CarbonImmutable;

/** Grant, extend, shorten or date a trial on an account that Stripe is not billing. */
class TrialSetAction extends WorkspaceAction
{
    public function key(): string
    {
        return 'owner_set_trial';
    }

    public function description(): string
    {
        return 'Grant, extend or shorten a trial, or set its end date';
    }

    public function rules(): array
    {
        return $this->baseRules() + [
            'days' => ['nullable', 'integer', 'between:-365,365', 'not_in:0', 'required_without:ends_on'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'required_without:days'],
            'timezone' => ['nullable', 'timezone'],
            'tier' => ['nullable', 'in:core,growth,agency'],
        ];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $workspace = $this->workspace($args['workspace']);
        $summary = $this->summary($workspace);
        $tz = $args['timezone'] ?? 'UTC';

        if ($this->liveSubscription($workspace) !== null) {
            throw new OwnerAppException('paid_subscription', 'Stripe is billing this account, so its trial date belongs to Stripe. '
                . 'Change it in Stripe, or grant temporary access, which leaves billing untouched.');
        }

        if ($summary->isComplimentary) {
            throw new OwnerAppException('refused', 'This account has complimentary access, so it has no trial to change.');
        }

        if ($summary->isAssigned && $summary->status?->value !== 'active') {
            throw new OwnerAppException('refused', 'This account is ' . $summary->status?->value . '. Restore it first.');
        }

        $current = $summary->trialEndsAt === null ? null : CarbonImmutable::instance($summary->trialEndsAt);
        $days = isset($args['days']) ? (int) $args['days'] : null;

        if (isset($args['ends_on'])) {
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $args['ends_on'], $tz)->endOfDay()->utc();
        } elseif ($days > 0) {
            $end = ($current !== null && $current->isFuture() ? $current : CarbonImmutable::now())->addDays($days);
        } else {
            if ($current === null) {
                throw new OwnerAppException('refused', 'There is no trial to shorten.');
            }

            $end = $current->addDays($days);
        }

        $end = $end->startOfSecond();

        if (! $end->isFuture()) {
            throw new OwnerAppException('refused', 'The new trial end must be in the future.');
        }

        $warnings = [];

        if (! $summary->isAssigned) {
            if (empty($args['tier'])) {
                throw new OwnerAppException('tier_required', 'This account has no plan yet. Choose which plan to trial.');
            }
        } elseif (isset($args['tier']) && $args['tier'] !== $summary->tier?->value) {
            throw new OwnerAppException('refused', 'This account is on ' . $summary->tierDisplayName
                . '. To give it another plan for a while, use temporary plan access.');
        }

        if ($summary->isAssigned && $current === null && $summary->graceStartedAt === null && $summary->lockedAt === null) {
            $warnings[] = 'This account has no end date today. After the new date it goes into the 3-day grace period and then locks.';
        }

        if ($summary->graceStartedAt !== null || $summary->lockedAt !== null) {
            $warnings[] = 'This also restores access: the account is currently in grace or locked.';
        }

        $name = $summary->isAssigned ? $summary->tierDisplayName : ucfirst((string) $args['tier']);

        return new ActionPlan(
            title: 'Set ' . $name . ' trial for ' . $workspace->name,
            lines: [
                ['label' => 'Account', 'value' => $workspace->name],
                ['label' => 'Plan', 'value' => (string) $name],
                ['label' => 'Current trial end', 'value' => $this->date($current, $tz)],
                ['label' => 'New trial end', 'value' => $this->date($end, $tz)],
                $this->accessNow($workspace),
                ['label' => 'Access after', 'value' => $name . ' trial: usable until ' . $this->date($end, $tz) . ', then a 3-day grace period, then locked.'],
                $this->billingLine($workspace),
            ],
            warnings: $warnings,
            // The computed end is excluded: "now + N days" moves every second and is not a change of state.
            state: $this->state($workspace),
            before: ['trial_ends_at' => $current?->toIso8601String()],
            after: ['trial_ends_at' => $end->toIso8601String()],
            subjectType: 'workspace',
            subjectRef: $workspace->uid,
            apply: function () use ($workspace, $summary, $end, $owner, $args, $tz): string {
                if ($summary->isAssigned) {
                    $this->entitlements->startProviderConfirmedTrial($workspace, $end, (int) $owner->id, $args['reason']);
                } else {
                    $this->entitlements->assignFirstPlan($workspace, WorkspacePlanTier::from($args['tier']), (int) $owner->id, $args['reason'], trialEndsAt: $end);
                }

                return 'Trial now ends ' . $this->date($end, $tz) . '.';
            },
        );
    }
}
