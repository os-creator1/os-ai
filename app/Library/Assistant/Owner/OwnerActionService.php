<?php

namespace App\Library\Assistant\Owner;

use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\Capability\InputSchema;
use App\Library\Opportunity\CanonicalJson;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Library\PlatformOwner\PlatformOwnerAuthority;
use App\Models\GroveOwnerProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Discover, prepare, confirm and cancel platform-owner actions. Authority is re-read from the database at every step;
 * the flag is off unless an operator turns it on. The caller's route must also apply PlatformOwnerAuthority's request
 * check (that is what refuses a View-as frame).
 */
final class OwnerActionService
{
    private const TTL_MINUTES = 10;

    public function __construct(
        private readonly OwnerActionRegistry $registry,
        private readonly PlatformOwnerAuthority $authority,
        private readonly PlatformAdminAuditLog $audit,
    ) {
    }

    /** @return array<int, array<string, mixed>> empty for anyone who is not a platform owner */
    public function discover(User $actor): array
    {
        if (! $this->allowed($actor)) {
            return [];
        }

        return array_values(array_map(fn (OwnerAction $a): array => [
            'id' => $a->key(),
            'description' => $a->description(),
            'input_schema' => InputSchema::fromRules($a->rules()),
        ], $this->registry->all()));
    }

    /** @param mixed $rawArgs */
    public function prepare(User $actor, string $key, mixed $rawArgs, string $clientRequestId): GroveOwnerProposal
    {
        $this->assertAllowed($actor);
        $action = $this->registry->get($key) ?? throw new AssistantActionRefused('unknown_action', 'That action does not exist.');
        $existing = GroveOwnerProposal::query()->where('user_id', $actor->id)->where('client_request_id', $clientRequestId)->first();

        if ($existing !== null) {
            return $existing;
        }

        $args = Validator::make(is_array($rawArgs) ? array_intersect_key($rawArgs, $action->rules()) : [], $action->rules())->validate();
        $preview = $action->preview($actor, $args);
        $resolved = $preview['resolved'];
        unset($preview['resolved']);
        $fingerprint = $action->fingerprint($actor, $resolved);

        $proposal = GroveOwnerProposal::query()->create([
            'uid' => (string) Str::uuid(),
            'user_id' => $actor->id,
            'action_key' => $key,
            'params' => $resolved,
            'preview' => $preview,
            'params_hash' => $this->hash($key, $resolved, (int) $actor->id, $preview, $fingerprint),
            'state_fingerprint' => $fingerprint,
            'status' => 'pending',
            'client_request_id' => $clientRequestId,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);
        $this->audit->record((int) $actor->id, 'grove.proposed', 'grove_action', $proposal->uid, 'Prepared ' . $key);

        return $proposal;
    }

    public function token(GroveOwnerProposal $proposal): string
    {
        return hash_hmac('sha256', 'owner|' . $proposal->uid . '|' . $proposal->params_hash, (string) config('app.key'));
    }

    public function confirm(User $actor, string $uid, string $token): GroveOwnerProposal
    {
        $this->assertAllowed($actor);

        return DB::transaction(function () use ($actor, $uid, $token): GroveOwnerProposal {
            $p = GroveOwnerProposal::query()->where('uid', $uid)->where('user_id', $actor->id)->lockForUpdate()->first()
                ?? throw new AssistantActionRefused('not_found', 'That action was not found.');

            if (! hash_equals($this->token($p), $token)) {
                throw new AssistantActionRefused('token_mismatch', 'The confirmation does not match what was shown.');
            }

            $gated = $this->registry->get($p->action_key);

            if ($p->status === 'pending' && $gated instanceof RequiresStepUp && $gated->requiresStepUp($p->params)
                && ! (app()->bound(OwnerStepUp::class) && app(OwnerStepUp::class)->verified($actor, $p->action_key))) {
                throw new AssistantActionRefused('step_up_required', 'Confirm it is you in the owner app first. Nothing was done.');
            }

            // A repeated confirm returns the recorded result; nothing runs twice.
            if ($p->status !== 'pending') {
                return $p;
            }

            $action = $this->registry->get($p->action_key);
            $stale = $action === null
                || $p->expires_at->isPast()
                || ! hash_equals($p->params_hash, $this->hash($p->action_key, $p->params, (int) $p->user_id, $p->preview, $p->state_fingerprint))
                || ! hash_equals($p->state_fingerprint, $action->fingerprint($actor, $p->params));

            if ($stale) {
                $p->update(['status' => 'stale', 'result' => ['ok' => false, 'message' => 'Something changed, so nothing was done. Prepare it again.']]);
            } else {
                try {
                    // A nested transaction: a failing action leaves none of its own writes behind.
                    $outcome = DB::transaction(fn (): array => $action->execute($actor, $p->params));
                    $p->update(['status' => 'completed', 'result' => ['ok' => true] + $outcome]);
                } catch (AssistantActionRefused $e) {
                    $p->update(['status' => 'failed', 'result' => ['ok' => false, 'message' => $e->getMessage()]]);
                } catch (\Throwable $e) {
                    report($e);
                    $p->update(['status' => 'failed', 'result' => ['ok' => false, 'message' => 'That could not be completed.']]);
                }
            }

            $this->audit->record((int) $actor->id, 'grove.' . $p->status, 'grove_action', $p->uid, $p->status . ' ' . $p->action_key);

            return $p;
        });
    }

    public function cancel(User $actor, string $uid): GroveOwnerProposal
    {
        $this->assertAllowed($actor);
        $p = GroveOwnerProposal::query()->where('uid', $uid)->where('user_id', $actor->id)->first()
            ?? throw new AssistantActionRefused('not_found', 'That action was not found.');

        if ($p->status === 'pending') {
            $p->update(['status' => 'declined']);
            $this->audit->record((int) $actor->id, 'grove.declined', 'grove_action', $p->uid, 'declined ' . $p->action_key);
        }

        return $p;
    }

    private function allowed(User $actor): bool
    {
        return (bool) config('grove.owner_actions_enabled') && (bool) User::query()->whereKey($actor->id)->value('is_admin');
    }

    private function assertAllowed(User $actor): void
    {
        if (! config('grove.owner_actions_enabled')) {
            throw new AssistantActionRefused('disabled', 'Owner actions are switched off.');
        }

        $this->authority->assertAdministrator((int) $actor->id);
    }

    private function hash(string $key, array $params, int $userId, array $preview, string $fingerprint): string
    {
        return hash('sha256', CanonicalJson::encode(['tool' => $key, 'params' => $params, 'user' => $userId, 'preview' => $preview, 'state' => $fingerprint]));
    }
}
