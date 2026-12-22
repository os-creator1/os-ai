<?php

namespace App\Library\AgencySeo;

use App\Library\AgencySeo\Gbp\ProfileWriter;
use App\Library\GbpPublishing\GbpPublisher;
use App\Models\AgencySeoTask;

/** For each recommendation: what happens to it, said plainly. */
final class Handling
{
    public const LABELS = [
        'done' => 'Executed automatically',
        'approval' => 'Prepared: runs automatically when you approve',
        'credentials' => 'Blocked: connection or server switch missing',
        'manual' => 'Manual: the provider does not allow it',
        'closed' => 'Closed',
    ];

    public static function of(AgencySeoTask $task): string
    {
        if (in_array($task->status, [TaskStatus::Completed, TaskStatus::Verified, TaskStatus::Scheduled, TaskStatus::Executing, TaskStatus::Approved], true)) {
            return 'done';
        }
        if (in_array($task->status, [TaskStatus::Rejected, TaskStatus::RolledBack, TaskStatus::Superseded], true)) {
            return 'closed';
        }
        $action = $task->action_type;
        if (in_array($task->rule_id, ['GBP-CONNECT', 'DATA-MISSING', 'REV-LINK', 'WEB-EXISTS'], true) || ($action === 'rank_package' && $task->status === TaskStatus::Blocked)) {
            return 'credentials';
        }
        if (in_array($action, ['manual', 'manual_public', 'static_patch'], true)) {
            return 'manual';
        }
        $off = match (true) {
            $action === 'gbp_profile' => ! ProfileWriter::enabled(),
            $action === 'gbp_item', $action === 'content' && ($task->payload['type'] ?? '') === 'gbp_post' => ! GbpPublisher::enabled(),
            $action === 'rank_package' => ! config('seo.rank_tracking.enabled'),
            $action === 'geo_scan' => ! config('agency_seo.geo_grid.enabled'),
            default => false,
        };

        return $off ? 'credentials' : 'approval';
    }
}
