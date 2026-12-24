<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Library\Entitlement\EntitlementManager;
use App\Library\Entitlement\WorkspaceEntitlementSummary;
use App\Library\OwnerApp\Actions\OwnerAction;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformOwner\AccountDeletion\PermanentlyDeletedAccounts;
use App\Models\PlatformSubscription;
use App\Models\Workspace;

/** Shared lookups for actions on one account. */
abstract class WorkspaceAction implements OwnerAction
{
    public function __construct(protected readonly EntitlementManager $entitlements)
    {
    }

    public function sensitive(): bool
    {
        return true;
    }

    protected function baseRules(): array
    {
        return ['workspace' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:3', 'max:500']];
    }

    protected function workspace(string $uid): Workspace
    {
        return Workspace::query()->where('uid', $uid)
            ->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'workspaces.id'))->first()
            ?? throw new OwnerAppException('not_found', 'That account does not exist.', 404);
    }

    protected function summary(Workspace $workspace): WorkspaceEntitlementSummary
    {
        return $this->entitlements->getWorkspaceEntitlementSummary($workspace);
    }

    /** A Stripe subscription that can still charge. Local trial or plan edits would diverge from it. */
    protected function liveSubscription(Workspace $workspace): ?PlatformSubscription
    {
        $sub = PlatformSubscription::query()->where('workspace_id', $workspace->id)->first();

        return $sub !== null && $sub->provider_subscription_id !== null && ! $sub->status->isTerminal() ? $sub : null;
    }

    protected function billingLine(Workspace $workspace): array
    {
        $sub = $this->liveSubscription($workspace);

        return ['label' => 'Billing', 'value' => $sub === null
            ? 'No live Stripe subscription. Nothing is charged by this.'
            : 'Stripe subscription (' . $sub->status->value . ') stays exactly as it is.'];
    }

    /** Everything an entitlement decision depends on, for the stale-preview check. */
    protected function state(Workspace $workspace): array
    {
        $s = $this->summary($workspace);
        $sub = PlatformSubscription::query()->where('workspace_id', $workspace->id)->first(['status', 'provider_subscription_id']);
        $overrides = array_map(fn ($o) => $o->value, $s->overrides);
        ksort($overrides);

        return [
            'assigned' => $s->isAssigned, 'tier' => $s->tier?->value, 'status' => $s->status?->value,
            'complimentary' => $s->isComplimentary, 'trial' => $s->trialEndsAt?->getTimestamp(),
            'grace' => $s->graceStartedAt?->getTimestamp(), 'locked' => $s->lockedAt?->getTimestamp(),
            'overrides' => $overrides, 'subscription' => [$sub?->status?->value, $sub?->provider_subscription_id],
        ];
    }

    protected function date(?\DateTimeInterface $at, string $tz = 'UTC'): string
    {
        return $at === null ? 'None' : \Carbon\CarbonImmutable::instance($at)->setTimezone($tz)->format('M j, Y H:i T');
    }
}
