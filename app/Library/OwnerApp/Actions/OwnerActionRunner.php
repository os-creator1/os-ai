<?php

namespace App\Library\OwnerApp\Actions;

use App\Library\OwnerApp\Auth\OwnerAccess;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Models\OwnerApp\OwnerDevice;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Preview, then confirm. Execution re-plans from current state and refuses unless the fingerprint still matches the
 * preview the owner saw; one idempotency key produces at most one effect; the change and its audit row commit together.
 */
final class OwnerActionRunner
{
    /** @param array<string, OwnerAction> $actions */
    public function __construct(
        private readonly array $actions,
        private readonly OwnerAccess $access,
        private readonly PlatformAdminAuditLog $audit,
    ) {
    }

    public function discover(): array
    {
        return array_values(array_map(fn (OwnerAction $a) => [
            'key' => $a->key(),
            'description' => $a->description(),
            'sensitive' => $a->sensitive(),
            'arguments' => array_keys($a->rules()),
        ], $this->actions));
    }

    public function preview(User $owner, string $key, array $args): array
    {
        $action = $this->action($owner, $key);
        $clean = $this->validate($action, $args);
        $plan = $this->plan($action, $owner, $clean);

        return [
            'action' => $key,
            'title' => $plan->title,
            'lines' => $plan->lines,
            'warnings' => $plan->warnings,
            'requires_step_up' => $action->sensitive(),
            'fingerprint' => $this->fingerprint($key, $clean, $plan),
        ];
    }

    public function execute(User $owner, ?OwnerDevice $device, string $key, array $args, string $fingerprint, string $idempotencyKey): array
    {
        $action = $this->action($owner, $key);
        $clean = $this->validate($action, $args);

        if ($replay = $this->replay($owner, $key, $fingerprint, $idempotencyKey)) {
            return $replay;
        }

        if ($action->sensitive() && ($device === null || $device->step_up_until === null || $device->step_up_until->isPast())) {
            throw new OwnerAppException('step_up_required', 'Enter your password to confirm this action.', 403);
        }

        try {
            return DB::transaction(function () use ($owner, $action, $key, $clean, $fingerprint, $idempotencyKey): array {
                // Claimed first: a concurrent duplicate blocks here and then hits the unique key.
                DB::table('owner_action_receipts')->insert([
                    'idempotency_key' => $idempotencyKey, 'actor_user_id' => $owner->id, 'action' => $key,
                    'fingerprint' => $fingerprint,
                ]);

                $this->lockSubject($clean);
                $plan = $this->plan($action, $owner, $clean);

                if (! hash_equals($this->fingerprint($key, $clean, $plan), $fingerprint)) {
                    throw new OwnerAppException('stale_preview', 'This changed since you previewed it. Review it again.', 409);
                }

                $message = $this->translating($plan->apply);
                $this->audit->record((int) $owner->id, 'owner_app.' . $key, $plan->subjectType, $plan->subjectRef,
                    $plan->title, $clean['reason'] ?? null, ['before' => $plan->before, 'after' => $plan->after]);

                $result = ['status' => 'completed', 'message' => $message];
                DB::table('owner_action_receipts')->where('idempotency_key', $idempotencyKey)->update(['result' => json_encode($result)]);

                return $result;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->replay($owner, $key, $fingerprint, $idempotencyKey)
                ?? throw new OwnerAppException('busy', 'That action is already running.', 409);
        }
    }

    /**
     * Apply and audit an action whose preview, confirmation, password re-entry and single execution are handled by the
     * caller (Grove's proposal service). Runs inside the caller's transaction.
     */
    public function apply(User $owner, string $key, array $args): string
    {
        $action = $this->action($owner, $key);
        $clean = $this->validate($action, $args);

        return DB::transaction(function () use ($owner, $action, $key, $clean): string {
            $this->lockSubject($clean);
            $plan = $this->plan($action, $owner, $clean);
            $message = $this->translating($plan->apply);
            $this->audit->record((int) $owner->id, 'owner_app.' . $key, $plan->subjectType, $plan->subjectRef,
                $plan->title, $clean['reason'] ?? null, ['before' => $plan->before, 'after' => $plan->after]);

            return $message;
        });
    }

    /** Two confirmations for the same thing run one after the other, so the second plans from the first's result. */
    private function lockSubject(array $args): void
    {
        if (isset($args['workspace'])) {
            \App\Models\Workspace::query()->where('uid', $args['workspace'])->lockForUpdate()->first(['id']);
        }

        if (isset($args['announcement'])) {
            \App\Models\PlatformAnnouncement::query()->where('uid', $args['announcement'])->lockForUpdate()->first(['id']);
        }
    }

    private function replay(User $owner, string $key, string $fingerprint, string $idempotencyKey): ?array
    {
        $receipt = DB::table('owner_action_receipts')->where('idempotency_key', $idempotencyKey)->first();

        if ($receipt === null || $receipt->result === null) {
            return null;
        }

        if ((int) $receipt->actor_user_id !== (int) $owner->id || $receipt->action !== $key || $receipt->fingerprint !== $fingerprint) {
            throw new OwnerAppException('idempotency_conflict', 'That request id was already used for something else.', 409);
        }

        return array_merge(json_decode($receipt->result, true), ['status' => 'replayed']);
    }

    private function action(User $owner, string $key): OwnerAction
    {
        if (! $this->access->allows((int) $owner->id)) {
            throw new OwnerAppException('forbidden', 'Not permitted.', 403);
        }

        return $this->actions[$key] ?? throw new OwnerAppException('unknown_action', 'Unknown action.', 404);
    }

    private function validate(OwnerAction $action, array $args): array
    {
        $rules = $action->rules();

        return Validator::make(array_intersect_key($args, $rules), $rules)->validate();
    }

    /** Domain refusals become a readable message; authorization and programming errors are not swallowed. */
    private function plan(OwnerAction $action, User $owner, array $args): ActionPlan
    {
        return $this->translating(fn () => $action->plan($owner, $args));
    }

    /**
     * The existing services refuse with App\Exceptions\* (or a plain Runtime/InvalidArgument exception). Those become a
     * readable refusal; database, authorization and programming errors are not swallowed.
     */
    private function translating(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (OwnerAppException | \Illuminate\Validation\ValidationException | \Illuminate\Auth\Access\AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($e instanceof \InvalidArgumentException || $e::class === \RuntimeException::class || str_starts_with($e::class, 'App\\Exceptions\\')) {
                throw new OwnerAppException('refused', $e->getMessage());
            }

            throw $e;
        }
    }

    private function fingerprint(string $key, array $args, ActionPlan $plan): string
    {
        ksort($args);

        return hash_hmac('sha256', json_encode([$key, $args, $plan->state]), (string) config('app.key'));
    }
}
