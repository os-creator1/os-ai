<?php

namespace App\Library\AgencySeo;

use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoTask;
use App\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * Keeps one client's tasks in step with what the planner sees now. One row per (rule, subject): nothing is duplicated,
 * a rejection is remembered until the underlying facts change, and an approval of something that has since changed is
 * thrown away.
 */
final class TaskStore
{
    public function __construct(private readonly AgencySeoContext $context) {}

    /** What the recommendation was built from. A different hash means a different recommendation. */
    public static function hash(array $draft): string
    {
        $basis = [Rulebook::VERSION, $draft['current'], $draft['proposed'], $draft['payload'], $draft['cost'], $draft['blocked']];

        return hash('sha256', json_encode(self::sorted($basis), JSON_THROW_ON_ERROR));
    }

    /** JSON columns do not keep key order, so order never takes part in a comparison. */
    private static function sorted(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value);

            return array_map(self::sorted(...), $value);
        }

        return $value;
    }

    /**
     * @param  list<array<string, mixed>>  $drafts
     * @return array{created: int, updated: int, closed: int}
     */
    public function sync(AgencyClientWorkspaceRelationship $link, Business $business, array $drafts): array
    {
        $agencyId = (int) $link->agency_workspace_id;
        $counts = ['created' => 0, 'updated' => 0, 'closed' => 0];

        // Once the change is live the planner stops asking for it. Record it as done before that silence closes the task.
        $waiting = AgencySeoTask::query()->where('agency_workspace_id', $agencyId)->where('business_id', $business->id)
            ->where('status', TaskStatus::Blocked->value)->whereNotNull('executed_at')->whereIn('action_type', ['website_meta', 'content', 'static_patch'])->get();
        foreach ($waiting as $task) {
            app(TaskRunner::class)->confirmPublished($task);
        }

        DB::transaction(function () use ($link, $agencyId, $business, $drafts, &$counts) {
            $existing = AgencySeoTask::query()->where('agency_workspace_id', $agencyId)->where('business_id', $business->id)
                ->lockForUpdate()->get()->keyBy(fn (AgencySeoTask $t) => $t->rule_id.'|'.$t->subject);
            $seen = [];

            foreach ($drafts as $draft) {
                if ($this->context->decision($agencyId, (int) $business->id, $draft['permission']) === Permissions::DISABLED) {
                    continue;
                }
                $key = $draft['rule'].'|'.$draft['subject'];
                $seen[$key] = true;
                $task = $existing->get($key);
                $hash = self::hash($draft);
                $rule = Rulebook::get($draft['rule']);
                $values = [
                    'relationship_id' => $link->id, 'category' => self::category($draft, $rule), 'action_type' => $draft['action'],
                    'priority' => $draft['priority'] ?? $rule['priority'], 'title' => $draft['title'], 'reason' => $draft['reason'] ?? $rule['reason'],
                    'expected_benefit' => $rule['benefit'], 'risk' => $rule['risk'], 'evidence' => $draft['evidence'],
                    // `at`: when it was read, which is what the Google retention purge ages it by.
                    'current_value' => $draft['current'] === null ? null : ['v' => $draft['current'], 'at' => now()->timestamp],
                    'proposed_value' => $draft['proposed'] === null ? null : ['v' => $draft['proposed']],
                    'payload' => $draft['payload'] + ['permission' => $draft['permission']],
                    'public_change' => $draft['public'], 'cost_micros' => $draft['cost'], 'recurring_cost' => $draft['recurring'],
                    'manual_url' => $draft['url'], 'input_hash' => $hash,
                ];
                $open = $draft['blocked'] ? TaskStatus::Blocked : TaskStatus::AwaitingApproval;

                if ($task === null) {
                    $task = AgencySeoTask::query()->create($values + [
                        'agency_workspace_id' => $agencyId, 'business_id' => $business->id, 'rule_id' => $draft['rule'],
                        'subject' => $draft['subject'], 'status' => $open,
                    ]);
                    $counts['created']++;
                    ActivityLog::task($task, 'discovered', 'Prepared "'.$task->title.'" for '.$business->name.'.');

                    continue;
                }

                $same = $task->input_hash === $hash && (int) $task->relationship_id === (int) $link->id;
                $status = $task->status;

                if ($status === TaskStatus::Executing) {
                    continue;
                }
                if ($same) {
                    // The retention purge blanked it; this read supplies it again. Review text stays gone.
                    if ($task->current_value === null && $values['current_value'] !== null && $draft['rule'] !== 'REV-REPLY' && $status->isOpen()) {
                        $task->update(['current_value' => $values['current_value']]);
                    }
                    // The condition is back after being closed as no longer needed, or a snooze ran out.
                    if ($status === TaskStatus::Superseded
                        || ($status === TaskStatus::Snoozed && $task->snoozed_until?->isPast())) {
                        $task->update(['status' => $open, 'snoozed_until' => null]);
                    }

                    continue;
                }
                if ($status->isOpen() || in_array($status, [TaskStatus::Approved, TaskStatus::Failed, TaskStatus::Rejected, TaskStatus::Superseded], true)
                    || in_array($status, [TaskStatus::Completed, TaskStatus::Verified, TaskStatus::RolledBack], true)) {
                    $task->update($values + [
                        'status' => $open, 'edited' => false, 'approved_at' => null, 'approved_by_user_id' => null, 'attempts' => 0,
                        'failure_reason' => null, 'rejection_reason' => null, 'snoozed_until' => null, 'executed_at' => null, 'verified_at' => null,
                    ]);
                    $counts['updated']++;
                    ActivityLog::task($task, 'updated', '"'.$task->title.'" for '.$business->name.' changed because the underlying information changed.'
                        .($status === TaskStatus::Approved ? ' The earlier approval no longer applies.' : ''));
                }
            }

            foreach ($existing as $key => $task) {
                if (isset($seen[$key]) || ! $task->status->isOpen() && $task->status !== TaskStatus::Approved) {
                    continue;
                }
                // Map scans are requested by hand, not planned, so the planner's silence does not close them.
                if ($task->action_type === 'geo_scan' || $task->rule_id === \App\Library\GbpAutopilot\ChangeRequests::RULE) {
                    continue;
                }
                $task->update(['status' => TaskStatus::Superseded]);
                $counts['closed']++;
                ActivityLog::task($task, 'closed', '"'.$task->title.'" is no longer needed for '.$business->name.'.');
            }
        });

        return $counts;
    }

    private static function category(array $draft, array $rule): string
    {
        return $draft['recurring'] || $draft['cost'] > 0 ? 'paid' : $rule['category'];
    }
}
