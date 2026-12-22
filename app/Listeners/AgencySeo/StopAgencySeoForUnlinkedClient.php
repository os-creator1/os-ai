<?php

namespace App\Listeners\AgencySeo;

use App\Events\Workspace\AgencyClientRelationshipTerminated;
use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencyRankApproval;
use App\Library\AgencySeo\TaskStatus;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\BusinessLocalSeoSetting;
use App\Models\GbpPublishItem;

/**
 * Unlinking a client stops the agency's SEO work at once: pending items are closed, agency-funded tracking stops, and
 * automations the agency switched on are switched off. The client's data and history stay with the client.
 */
final class StopAgencySeoForUnlinkedClient
{
    public function handle(AgencyClientRelationshipTerminated $event): void
    {
        $link = AgencyClientWorkspaceRelationship::query()->find($event->relationshipId);
        if ($link === null) {
            return;
        }
        AgencyRankApproval::stop((int) $link->id);

        foreach (Business::query()->where('workspace_id', $link->client_workspace_id)->get() as $business) {
            $tasks = AgencySeoTask::query()->where('agency_workspace_id', $link->agency_workspace_id)->where('business_id', $business->id)->get();

            foreach ($tasks as $task) {
                // Approved but not yet sent to Google: take the approval back.
                if ($task->action_type === 'gbp_item' && $task->status === TaskStatus::Scheduled) {
                    GbpPublishItem::query()->where('business_id', $business->id)->where('uid', $task->payload['item'])
                        ->where('status', GbpPublishItem::STATUS_APPROVED)
                        ->update(['status' => GbpPublishItem::STATUS_DRAFT, 'approved_at' => null, 'approved_by_user_id' => null]);
                }
                if ($task->action_type === 'review_policy' && $task->status === TaskStatus::Completed) {
                    BusinessLocalSeoSetting::query()->where('business_id', $business->id)->update(['auto_review_requests' => false]);
                }
                if (! in_array($task->status, [TaskStatus::Completed, TaskStatus::Verified, TaskStatus::Rejected, TaskStatus::RolledBack], true)) {
                    $task->update(['status' => TaskStatus::Superseded, 'failure_reason' => 'The client was unlinked from the agency.', 'scheduled_for' => null]);
                }
            }

            if ($tasks->isNotEmpty()) {
                ActivityLog::record((int) $link->agency_workspace_id, (int) $business->id, 'unlinked', $business->name.' was unlinked. Agency SEO work for them stopped.');
            }
        }
    }
}
