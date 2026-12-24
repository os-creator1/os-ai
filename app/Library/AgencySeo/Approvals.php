<?php

namespace App\Library\AgencySeo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Jobs\AgencySeo\RunAgencySeoTask;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpPublishing\GbpPublisher;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Everything a person can do with a task in the approval queue. Each call re-checks who is asking, that the client is
 * still theirs and that the task is still the one they looked at; a forged or stale id changes nothing.
 */
final class Approvals
{
    public const LIMITS = ['seo_title' => 70, 'meta_description' => 160, 'title' => 70, 'description' => 160, 'gbp_description' => 750,
        'content_post' => 1500, 'content_page' => 20000];

    public function __construct(
        private readonly AgencySeoContext $context,
        private readonly GbpPublisher $publisher,
        private readonly Executor $executor,
    ) {}

    /** @throws ExecutionRefused */
    public function approve(User $actor, Workspace $agency, string $uid, string $token, ?int $autopilot = null): AgencySeoTask
    {
        $task = $this->locked($actor, $agency, $uid, fn (AgencySeoTask $task, Business $business) => $this->claim($actor, $agency, $task, $business, $token, $autopilot));
        RunAgencySeoTask::dispatch((int) $task->id);

        return $task->refresh();
    }

    private function claim(User $actor, Workspace $agency, AgencySeoTask $task, Business $business, string $token, ?int $autopilot): AgencySeoTask
    {
        $this->assertStatus($task, [TaskStatus::AwaitingApproval]);
        if (! hash_equals($task->token(), $token)) {
            throw new ExecutionRefused('This item changed after you opened it. Review it again before approving.');
        }
        $permission = (string) ($task->payload['permission'] ?? '');
        if ($this->context->decision((int) $agency->id, (int) $business->id, $permission) === Permissions::DISABLED) {
            throw new ExecutionRefused('This kind of action is switched off in Automation settings.');
        }
        if (GbpSettings::mode((int) $agency->id, (int) $business->id) === GbpSettings::MANUAL && self::writesToGoogle($task)) {
            throw new ExecutionRefused('This client is in Manual mode: MotionGrove does not change their Google profile.');
        }
        if ($this->context->paused((int) $agency->id, (int) $business->id)) {
            throw new ExecutionRefused('Automation is paused. Resume it before approving.');
        }
        if ($task->recurring_cost || $task->cost_micros > 0 || in_array($task->action_type, ['rank_package', 'geo_scan'], true)) {
            if (! $this->context->maySpend($actor, $agency)) {
                throw new ExecutionRefused('Only the agency owner can approve spending.');
            }
            $refusal = AgencyBudget::refusal((int) $agency->id, (int) $business->id, (int) $task->cost_micros);
            if ($refusal !== null) {
                throw new ExecutionRefused($refusal);
            }
        }

        // The conditional update is what makes a double click or two tabs approve once.
        $claimed = AgencySeoTask::query()->whereKey($task->id)->where('status', TaskStatus::AwaitingApproval->value)
            ->where('input_hash', $task->input_hash)->update([
                'status' => TaskStatus::Approved->value, 'approved_by_user_id' => $actor->id, 'approved_at' => now(),
                'attempts' => 0, 'failure_reason' => null, 'scheduled_for' => $this->calendarDate($task),
                // Exactly what was approved; the runner refuses anything else.
                'payload' => json_encode(['approved_token' => $task->token()] + ($autopilot === null ? [] : ['autopilot' => $autopilot])
                    + array_diff_key($task->payload, ['autopilot' => 1])),
            ]);
        if ($claimed !== 1) {
            throw new ExecutionRefused('This item was already handled.');
        }
        $task->refresh();
        ActivityLog::task($task, 'approved', ($autopilot === null ? 'Approved "' : 'Autopilot approved "').$task->title.'" for '.$business->name.'.',
            ['actor_user_id' => $actor->id] + ($autopilot === null ? ['trigger' => 'approved'] : []));

        return $task;
    }

    /** Would approving this send something to Google? */
    public static function writesToGoogle(AgencySeoTask $task): bool
    {
        return in_array($task->action_type, ['gbp_item', 'gbp_profile'], true)
            || ($task->action_type === 'content' && ($task->payload['type'] ?? null) === 'gbp_post');
    }

    /** Posts and articles wait for their calendar date; everything else runs as soon as it is approved. */
    private function calendarDate(AgencySeoTask $task): ?Carbon
    {
        if ($task->action_type !== 'content' || ! in_array($task->payload['type'] ?? null, ['gbp_post', 'article'], true)) {
            return null;
        }
        $on = Carbon::parse($task->payload['on'])->setTime(14, 0);

        return $on->isFuture() ? $on : null;
    }

    /**
     * @param  list<array{uid: string, token: string}>  $items
     * @return array{approved: int, refused: list<string>}
     */
    public function approveMany(User $actor, Workspace $agency, array $items): array
    {
        $approved = 0;
        $refused = [];
        foreach (array_slice($items, 0, 100) as $item) {
            try {
                $this->approve($actor, $agency, (string) ($item['uid'] ?? ''), (string) ($item['token'] ?? ''));
                $approved++;
            } catch (ExecutionRefused $e) {
                $refused[] = $e->getMessage();
            }
        }

        return ['approved' => $approved, 'refused' => array_values(array_unique($refused))];
    }

    public function reject(User $actor, Workspace $agency, string $uid, ?string $reason = null): void
    {
        $this->locked($actor, $agency, $uid, function (AgencySeoTask $task, Business $business) use ($actor, $reason) {
            $this->assertStatus($task, [TaskStatus::AwaitingApproval, TaskStatus::Snoozed, TaskStatus::Blocked]);
            if ($task->action_type === 'gbp_item') {
                $this->publisher->reject($business, [$task->payload['item']]);
            }
            $task->update(['status' => TaskStatus::Rejected, 'rejection_reason' => mb_substr((string) $reason, 0, 250) ?: null, 'snoozed_until' => null]);
            ActivityLog::task($task, 'rejected', 'Rejected "'.$task->title.'" for '.$business->name.'.', ['actor_user_id' => $actor->id]);
        });
    }

    public function snooze(User $actor, Workspace $agency, string $uid, int $days): void
    {
        $this->locked($actor, $agency, $uid, function (AgencySeoTask $task, Business $business) use ($actor, $days) {
            $this->assertStatus($task, [TaskStatus::AwaitingApproval, TaskStatus::Blocked, TaskStatus::Snoozed]);
            $until = Carbon::now()->addDays(max(1, min(90, $days)));
            $task->update(['status' => TaskStatus::Snoozed, 'snoozed_until' => $until]);
            ActivityLog::task($task, 'snoozed', 'Snoozed "'.$task->title.'" for '.$business->name.' until '.$until->format('M j').'.', ['actor_user_id' => $actor->id]);
        });
    }

    public function edit(User $actor, Workspace $agency, string $uid, string $value): AgencySeoTask
    {
        return $this->locked($actor, $agency, $uid, function (AgencySeoTask $task, Business $business) use ($actor, $value) {
            $this->assertStatus($task, [TaskStatus::AwaitingApproval]);
            if (! $task->editable()) {
                throw new ExecutionRefused('This item has no text to edit.');
            }
            $value = trim($value);
            $max = self::LIMITS[$task->payload['field'] ?? ''] ?? (($task->payload['kind'] ?? '') === 'review_reply' ? 4000 : GbpPublishItem::POST_MAX_CHARS);
            if ($value === '' || mb_strlen($value) > $max) {
                throw ValidationException::withMessages(['value' => 'Enter between 1 and '.$max.' characters.']);
            }
            $task->update(['proposed_value' => ['v' => $value], 'edited' => true]);
            ActivityLog::task($task, 'edited', 'Edited "'.$task->title.'" for '.$business->name.'.', ['actor_user_id' => $actor->id]);

            return $task;
        });
    }

    /** The person says a manual step is done. It stays "completed, not verified" until the data shows it. */
    public function markDone(User $actor, Workspace $agency, string $uid): void
    {
        $this->locked($actor, $agency, $uid, function (AgencySeoTask $task, Business $business) use ($actor) {
            $this->assertStatus($task, [TaskStatus::Blocked]);
            $task->update(['status' => TaskStatus::Completed, 'executed_at' => now(), 'approved_by_user_id' => $task->approved_by_user_id ?? $actor->id]);
            ActivityLog::task($task, 'marked_done', 'Marked "'.$task->title.'" as done for '.$business->name.'. Not yet verified.', ['actor_user_id' => $actor->id]);
        });
    }

    public function retry(User $actor, Workspace $agency, string $uid): void
    {
        $this->locked($actor, $agency, $uid, function (AgencySeoTask $task) {
            if (! ($task->status === TaskStatus::Blocked && ($task->payload['retry'] ?? false))) {
                $this->assertStatus($task, [TaskStatus::Failed]);
            }
            // A failed item goes back to the queue for a fresh decision; nothing is replayed on an old approval.
            $task->update(['status' => TaskStatus::AwaitingApproval, 'failure_reason' => null, 'attempts' => 0, 'approved_at' => null, 'approved_by_user_id' => null]);
        });
    }

    public function rollback(User $actor, Workspace $agency, string $uid): string
    {
        $lock = Cache::lock('agency-seo:rollback:'.$uid, 120);
        if (! $lock->get()) {
            throw new ExecutionRefused('This is already being undone.');
        }
        try {
            [$task, $link, $business] = $this->resolve($actor, $agency, $uid);
            if ($task->rollback === null || ! in_array($task->status, [TaskStatus::Completed, TaskStatus::Verified, TaskStatus::Blocked], true)) {
                throw new ExecutionRefused('There is nothing to undo for this item.');
            }
            $message = $this->executor->rollback($task, $link, $business, $actor);
            $task->update(['status' => TaskStatus::RolledBack, 'rollback' => null]);
            ActivityLog::task($task, 'rolled_back', 'Rolled back "'.$task->title.'" for '.$business->name.'. '.$message, ['actor_user_id' => $actor->id]);

            return $message;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{0: AgencySeoTask, 1: AgencyClientWorkspaceRelationship, 2: Business}
     *
     * @throws ExecutionRefused
     */
    public function resolve(User $actor, Workspace $agency, string $uid, bool $lock = false): array
    {
        $task = AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('uid', $uid)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $business = $task === null ? null : Business::query()->find($task->business_id);
        $link = $business === null ? null : $this->context->relationship((int) $agency->id, $business);
        if (! $this->context->hasAuthority((int) $actor->id, $agency) || $link === null) {
            throw new ExecutionRefused('That item is not available.');
        }

        return [$task, $link, $business];
    }

    /**
     * Runs one decision on the task while its row is locked, so an edit, an approval and a refresh that overlap take
     * effect one after another, each seeing what the previous one left.
     */
    private function locked(User $actor, Workspace $agency, string $uid, \Closure $decision): mixed
    {
        return DB::transaction(function () use ($actor, $agency, $uid, $decision) {
            [$task, , $business] = $this->resolve($actor, $agency, $uid, true);

            return $decision($task, $business);
        });
    }

    /** @param  list<TaskStatus>  $allowed */
    private function assertStatus(AgencySeoTask $task, array $allowed): void
    {
        if (! in_array($task->status, $allowed, true)) {
            throw new ExecutionRefused('This item was already handled.');
        }
    }
}
