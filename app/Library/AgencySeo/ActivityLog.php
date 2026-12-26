<?php

namespace App\Library\AgencySeo;

use App\Models\AgencySeoActivity;
use App\Models\AgencySeoTask;
use Illuminate\Support\Str;

/** The activity timeline. Only things that actually happened are written, at the moment they happen. */
final class ActivityLog
{
    /** @param  array<string, mixed>  $extra */
    public static function record(int $agencyWorkspaceId, ?int $businessId, string $action, string $message, array $extra = []): void
    {
        if (isset($extra['failure_reason'])) {
            $extra['failure_reason'] = Str::limit($extra['failure_reason'], 180);
            $extra['result'] = 'failed';
        }

        AgencySeoActivity::query()->create($extra + [
            'agency_workspace_id' => $agencyWorkspaceId,
            'business_id' => $businessId,
            'action' => $action,
            'message' => Str::limit($message, 297),
            'trigger' => 'automatic',
            'result' => 'ok',
            'occurred_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    public static function task(AgencySeoTask $task, string $action, string $message, array $extra = []): void
    {
        // What Google held is temporary content (30 days): it never goes into the permanent timeline.
        $fromGoogle = $task->action_type === 'gbp_profile' || in_array($task->rule_id, \App\Library\GbpAutopilot\ProfileHistory::GOOGLE_RULES, true);

        self::record((int) $task->agency_workspace_id, (int) $task->business_id, $action, $message, $extra + [
            'task_id' => $task->id,
            'rule_id' => $task->rule_id,
            'old_value' => $fromGoogle ? null : $task->current_value,
            'new_value' => $fromGoogle ? null : $task->proposed_value,
            'cost_micros' => $action === 'completed' ? $task->cost_micros : 0,
        ]);
    }
}
