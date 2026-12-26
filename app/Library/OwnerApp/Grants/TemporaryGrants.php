<?php

namespace App\Library\OwnerApp\Grants;

use App\Enums\Entitlement\WorkspaceEntitlementTransitionType;
use App\Repositories\Contracts\WorkspaceEntitlementTransitionRepository;
use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Entitlement\WorkspaceEntitlementOverrideState as State;
use App\Library\Entitlement\EntitlementManager;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Models\OwnerApp\OwnerTemporaryGrant;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Temporary access with an automatic end. A grant is only a REMINDER TO UNDO: the access itself is an ordinary
 * entitlement override or complimentary flag written through EntitlementManager, so the backend enforces it everywhere
 * the plan is enforced. No Stripe object, price, subscription or billing row is read for writing or changed.
 *
 * Ending restores a value only if it is still what this grant set, so a later deliberate change is never overwritten.
 */
class TemporaryGrants
{
    public const OVERRIDES = 'overrides';

    public const COMPLIMENTARY = 'complimentary';

    public function __construct(
        private readonly EntitlementManager $entitlements,
        private readonly PlatformAdminAuditLog $audit,
        private readonly WorkspaceEntitlementTransitionRepository $transitions,
    ) {
    }

    /** @param array<string, mixed> $changes */
    public function record(Workspace $workspace, string $kind, string $label, array $changes, \DateTimeInterface $expiresAt, string $reason, int $actorId): OwnerTemporaryGrant
    {
        return OwnerTemporaryGrant::query()->create([
            'uid' => (string) Str::uuid(),
            'workspace_id' => $workspace->id,
            'kind' => $kind,
            'label' => mb_substr($label, 0, 191),
            // Anything recorded after this point is a later, deliberate change that ending the grant must not undo.
            'changes' => $changes + ['after_transition' => (int) $this->transitions->forWorkspace($workspace->id)->max('id')],
            'expires_at' => $expiresAt,
            'reason' => $reason,
            'actor_user_id' => $actorId,
        ]);
    }

    /** Feature keys an active grant on this Workspace currently owns: a new grant must not stack on them. */
    public function activeFeatureKeys(int $workspaceId): array
    {
        return OwnerTemporaryGrant::query()->where('workspace_id', $workspaceId)->where('status', OwnerTemporaryGrant::ACTIVE)
            ->where('kind', self::OVERRIDES)->get()->flatMap(fn ($g) => array_keys($g->changes['features'] ?? []))->unique()->values()->all();
    }

    public function hasActiveComplimentary(int $workspaceId): bool
    {
        return OwnerTemporaryGrant::query()->where('workspace_id', $workspaceId)->where('status', OwnerTemporaryGrant::ACTIVE)
            ->where('kind', self::COMPLIMENTARY)->exists();
    }

    /** A permanent web save can be a no-op to the entitlement manager. Retire only
     * the matching part of any temporary grant, even when no transition was emitted.
     */
    public function savePermanent(Workspace $workspace, ?PlatformFeature $feature, int $actor, string $reason, \Closure $save): void
    {
        DB::transaction(function () use ($workspace, $feature, $actor, $reason, $save): void {
            $grants = OwnerTemporaryGrant::query()->where('workspace_id', $workspace->id)
                ->where('kind', $feature === null ? self::COMPLIMENTARY : self::OVERRIDES)
                ->where('status', OwnerTemporaryGrant::ACTIVE)->orderBy('id')->lockForUpdate()->get();
            $save();
            foreach ($grants as $grant) {
                $changes = $grant->changes;
                if ($feature !== null) {
                    if (! isset($changes['features'][$feature->value])) {
                        continue;
                    }
                    unset($changes['features'][$feature->value]);
                }
                $key = $feature?->value ?? 'complimentary';
                $notes = array_replace($grant->end_notes ?? [], [$key => 'superseded by permanent web save']);
                if ($feature === null || empty($changes['features'])) {
                    $grant->forceFill(['status' => OwnerTemporaryGrant::REVOKED, 'ended_at' => now()]);
                } else {
                    $grant->changes = $changes;
                }
                $grant->forceFill(['end_notes' => $notes])->save();
                $this->audit->record($actor, 'owner_app.grant_superseded', 'workspace', $workspace->uid,
                    'Permanent access saved for ' . $key, $reason, ['grant' => $grant->uid, 'key' => $key]);
            }
        }, 3);
    }

    /** Ends one active grant. Returns false if it was already ended. */
    public function end(OwnerTemporaryGrant $grant, string $status, ?int $actorId = null): bool
    {
        return DB::transaction(function () use ($grant, $status, $actorId): bool {
            $locked = OwnerTemporaryGrant::query()->whereKey($grant->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== OwnerTemporaryGrant::ACTIVE) {
                return false;
            }

            $workspace = Workspace::query()->findOrFail($locked->workspace_id);
            // A suspended or inactive account cannot have its trial, grace or lock put back. The grant stays recorded
            // and ends on the first sweep after the account is active again; it cannot be used meanwhile.
            if ($locked->kind === self::COMPLIMENTARY && $this->needsActiveAccount($workspace, $locked->changes)) {
                return false;
            }

            // The writes are attributed to whoever ends it early, else the administrator who created it, else (if that
            // person is no longer an administrator) another administrator.
            $actor = $actorId ?? $this->administrator((int) $locked->actor_user_id);
            $notes = $locked->kind === self::COMPLIMENTARY
                ? $this->endComplimentary($workspace, $locked->changes, $actor)
                : $this->endOverrides($workspace, $locked->changes, $actor);

            $locked->forceFill(['status' => $status, 'ended_at' => now(), 'end_notes' => array_replace($locked->end_notes ?? [], $notes)])->save();
            $this->audit->record($actor, 'owner_app.grant_' . $status, 'workspace', $workspace->uid,
                'Temporary access ' . $status . ': ' . $locked->label, $locked->reason, ['grant' => $locked->uid, 'result' => $notes]);

            return true;
        });
    }

    public function waitsForActiveAccount(OwnerTemporaryGrant $grant): bool
    {
        return $grant->kind === self::COMPLIMENTARY
            && $this->needsActiveAccount(Workspace::query()->findOrFail($grant->workspace_id), $grant->changes);
    }

    private function needsActiveAccount(Workspace $workspace, array $changes): bool
    {
        $summary = $this->entitlements->getWorkspaceEntitlementSummary($workspace);
        $previous = $changes['previous'] ?? [];
        $restoresLifecycle = ($previous['locked'] ?? false) || ($previous['grace'] ?? false)
            || ! ($previous['assigned'] ?? true) || ($previous['trial_ends_at'] ?? null) !== null;

        return $restoresLifecycle && $summary->isComplimentary && $summary->status?->value !== 'active';
    }

    private function administrator(int $preferred): int
    {
        if (User::query()->whereKey($preferred)->where('is_admin', true)->exists()) {
            return $preferred;
        }

        return (int) (User::query()->where('is_admin', true)->orderBy('id')->value('id') ?? $preferred);
    }

    /** The scheduler sweep. One failing grant is logged and does not stop the others. */
    public function expireDue(): int
    {
        $ended = 0;

        OwnerTemporaryGrant::query()->where('status', OwnerTemporaryGrant::ACTIVE)->where('expires_at', '<=', now())
            ->orderBy('expires_at')->limit(200)->get()->each(function (OwnerTemporaryGrant $grant) use (&$ended): void {
                try {
                    $ended += $this->end($grant, OwnerTemporaryGrant::EXPIRED) ? 1 : 0;
                } catch (Throwable $e) {
                    Log::error('Owner temporary grant could not be ended', ['grant' => $grant->uid, 'exception' => $e::class]);
                }
            });

        return $ended;
    }

    private function laterTransitions(Workspace $workspace, array $changes): \Illuminate\Support\Collection
    {
        $after = $changes['after_transition'] ?? null;

        return $after === null ? collect() : $this->transitions->forWorkspace($workspace->id)->filter(fn ($t) => $t->id > $after);
    }

    private function endOverrides(Workspace $workspace, array $changes, int $actor): array
    {
        $current = $this->entitlements->getWorkspaceEntitlementSummary($workspace)->overrides;
        $notes = [];

        foreach ($changes['features'] ?? [] as $key => $change) {
            $feature = PlatformFeature::tryFrom((string) $key);
            $now = ($current[$key] ?? null)?->value;

            $later = $this->laterTransitions($workspace, $changes)->contains(fn ($t) => $t->feature_key?->value === $key);

            if ($feature === null || $now !== $change['applied'] || $later) {
                $notes[$key] = 'left unchanged: changed since the grant';

                continue;
            }

            if ($change['previous'] === null) {
                $this->entitlements->revertOverride($workspace, $feature, $actor);
            } else {
                $this->entitlements->createOrChangeOverride($workspace, $feature, State::from($change['previous']), $actor, 'Temporary access ended.');
            }

            $notes[$key] = 'restored';
        }

        return $notes;
    }

    private function endComplimentary(Workspace $workspace, array $changes, int $actor): array
    {
        if (! $this->entitlements->getWorkspaceEntitlementSummary($workspace)->isComplimentary) {
            return ['complimentary' => 'already removed'];
        }

        $regranted = $this->laterTransitions($workspace, $changes)->contains(fn ($t) => in_array($t->transition_type,
            [WorkspaceEntitlementTransitionType::ComplimentaryGranted, WorkspaceEntitlementTransitionType::ComplimentaryRevoked], true));

        if ($regranted) {
            return ['complimentary' => 'left unchanged: changed since the grant'];
        }

        $reason = 'Temporary complimentary access ended.';
        $this->entitlements->revokeComplimentaryStatus($workspace, $actor, $reason);
        $notes = ['complimentary' => 'removed'];
        $previous = $changes['previous'] ?? [];

        // An account that subscribed meanwhile now has its own lifecycle; leave it alone.
        $paying = \App\Models\PlatformSubscription::query()->where('workspace_id', $workspace->id)->get()
            ->contains(fn ($s) => $s->status->grantsAccess());

        if ($paying) {
            return $notes + ['lifecycle' => 'left unchanged: the account now subscribes'];
        }

        // Put back what stood before, so ending a grant never leaves an account with more than it had.
        $trialEnd = isset($previous['trial_ends_at']) ? \Carbon\CarbonImmutable::parse($previous['trial_ends_at']) : null;

        if ($previous['locked'] ?? false) {
            $this->entitlements->lockForNonPayment($workspace, $actor, $reason);
        } elseif (($previous['grace'] ?? false) || ! ($previous['assigned'] ?? true) || ($trialEnd !== null && ! $trialEnd->isFuture())) {
            $this->entitlements->enterGracePeriod($workspace, $actor, $reason);
        } elseif ($trialEnd !== null) {
            $this->entitlements->startProviderConfirmedTrial($workspace, $trialEnd, $actor, $reason);
        }

        return $notes + ['lifecycle' => 'restored'];
    }
}
