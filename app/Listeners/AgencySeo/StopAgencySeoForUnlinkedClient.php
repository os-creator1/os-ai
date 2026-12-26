<?php

namespace App\Listeners\AgencySeo;

use App\Models\AgencySeoContent;
use App\Events\Workspace\AgencyClientRelationshipTerminated;
use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencyRankApproval;
use App\Library\AgencySeo\TaskStatus;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoAuthorization;
use App\Models\AgencySeoClientSetting;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\BusinessLocalSeoSetting;
use App\Models\GbpPublishItem;
use Illuminate\Support\Facades\DB;

/**
 * Unlinking a client stops the agency's SEO work at once: pending items are closed, agency-funded tracking stops, and
 * spending approvals are revoked and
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
        $clients = Business::query()->where('workspace_id', $link->client_workspace_id)->pluck('id');
        // Spending approvals end with the relationship: linking the client again needs a new approval.
        AgencySeoAuthorization::query()->where('agency_workspace_id', $link->agency_workspace_id)->whereIn('business_id', $clients)
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
        AgencySeoClientSetting::query()->where('agency_workspace_id', $link->agency_workspace_id)->whereIn('business_id', $clients)
            ->update(['preset' => null, 'preset_ai' => false, 'preset_email' => false, 'preset_approved_by_user_id' => null,
                'preset_opted_out' => false, 'preset_excluded' => null, 'preset_pending' => null]);

        // Calendar posts already waiting in the publishing queue are taken back.
        $queued = AgencySeoContent::query()->where('agency_workspace_id', $link->agency_workspace_id)->whereIn('business_id', $clients)
            ->where('published_ref', 'like', 'gbp:%')->pluck('published_ref')->map(fn (string $ref) => substr($ref, 4));
        GbpPublishItem::query()->whereIn('business_id', $clients)->whereIn('uid', $queued)->where('status', GbpPublishItem::STATUS_APPROVED)
            ->update(['status' => GbpPublishItem::STATUS_DRAFT, 'approved_at' => null, 'approved_by_user_id' => null]);
        // One being sent right now cannot be recalled, but losing its approval means a failed send is not retried.
        GbpPublishItem::query()->whereIn('business_id', $clients)->whereIn('uid', $queued)->where('status', GbpPublishItem::STATUS_SENDING)
            ->update(['approved_at' => null, 'approved_by_user_id' => null]);

        // So is anything an agency user approved straight from the board, which leaves no task or calendar record.
        $agencyUsers = DB::table('workspaces')->where('id', $link->agency_workspace_id)->pluck('owner_user_id')
            ->merge(DB::table('workspace_memberships')->where('workspace_id', $link->agency_workspace_id)->pluck('user_id'));
        GbpPublishItem::query()->whereIn('business_id', $clients)->where('status', GbpPublishItem::STATUS_APPROVED)
            ->whereIn('approved_by_user_id', $agencyUsers)
            ->update(['status' => GbpPublishItem::STATUS_DRAFT, 'approved_at' => null, 'approved_by_user_id' => null]);

        foreach (Business::query()->where('workspace_id', $link->client_workspace_id)->get() as $business) {
            $tasks = AgencySeoTask::query()->where('agency_workspace_id', $link->agency_workspace_id)->where('business_id', $business->id)->get();

            foreach ($tasks as $task) {
                // Approved but not yet sent to Google: take the approval back.
                if ($task->action_type === 'gbp_item' && $task->approved_by_user_id !== null) {
                    GbpPublishItem::query()->where('business_id', $business->id)->where('uid', $task->payload['item'])
                        ->where('status', GbpPublishItem::STATUS_APPROVED)->where('approved_by_user_id', $task->approved_by_user_id)
                        ->update(['status' => GbpPublishItem::STATUS_DRAFT, 'approved_at' => null, 'approved_by_user_id' => null]);
                }
                if ($task->action_type === 'review_policy' && in_array($task->status, [TaskStatus::Completed, TaskStatus::Verified], true)) {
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
