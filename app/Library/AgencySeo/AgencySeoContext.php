<?php

namespace App\Library\AgencySeo;

use Illuminate\Support\Facades\DB;
use App\Enums\Business\BusinessStatus;
use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Library\GbpAutopilot\SelfManaged;
use App\Library\ViewAs\ViewAsManager;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoClientSetting;
use App\Models\AgencySeoSetting;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Auth;

/**
 * Who may do what, for which client, right now. Every write and every automated step asks here again; nothing is taken
 * from a request or remembered from when a task was created.
 */
final class AgencySeoContext
{
    public function __construct(private readonly AgencyClientRelationshipManager $relationships) {}

    /** The ACTIVE relationship between this agency and this Business's workspace, or null (unlinked, inactive, foreign). */
    public function relationship(int $agencyWorkspaceId, Business $business): ?AgencyClientWorkspaceRelationship
    {
        if ($business->status === BusinessStatus::Inactive) {
            return null;
        }
        // A business managing its own Google profile (never stored; see SelfManaged).
        if ($agencyWorkspaceId === (int) $business->workspace_id) {
            return app(SelfManaged::class)->link($business);
        }

        return AgencyClientWorkspaceRelationship::query()
            ->where('agency_workspace_id', $agencyWorkspaceId)
            ->where('client_workspace_id', $business->workspace_id)
            ->where('status', AgencyClientRelationshipStatus::Active->value)
            ->first();
    }

    /**
     * Run a write for a client only if, at this moment, the business still exists, is active and (when an agency is
     * given) is still linked to it. A job that was already running when an account was deleted writes nothing.
     */
    public function whileServing(int $businessId, ?int $agencyWorkspaceId, \Closure $write): bool
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($businessId, $agencyWorkspaceId, $write): bool {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->first();

            if ($business === null || $business->status === BusinessStatus::Inactive
                || ($agencyWorkspaceId !== null && $this->relationship($agencyWorkspaceId, $business) === null)) {
                return false;
            }

            $write();

            return true;
        });
    }

    /** The agency managing this Business now, or null. */
    public function agencyFor(Business $business): ?Workspace
    {
        $link = AgencyClientWorkspaceRelationship::query()->where('client_workspace_id', $business->workspace_id)
            ->where('status', AgencyClientRelationshipStatus::Active->value)->first();

        return $link?->agencyWorkspace;
    }

    /**
     * The workspace accountable for this business's Google automation: its agency, else the business's own workspace
     * when it manages itself, else none.
     */
    public function managerFor(Business $business): ?Workspace
    {
        return $this->agencyFor($business) ?? (app(SelfManaged::class)->link($business) === null ? null : $business->workspace);
    }

    public function eligible(Workspace $agency): bool
    {
        return $this->relationships->agencyWorkspaceHasManagementEligibility($agency)
            || app(SelfManaged::class)->businesses($agency)->isNotEmpty();
    }

    public function hasAuthority(int $userId, Workspace $agency): bool
    {
        return ($this->relationships->actorHasAgencyAuthority($userId, $agency) && $this->relationships->agencyWorkspaceHasManagementEligibility($agency))
            || app(SelfManaged::class)->hasAuthority($userId, $agency);
    }

    /** Spending is the agency owner's alone, never while viewing as someone else. */
    public function maySpend(?User $user, Workspace $agency): bool
    {
        if ($user === null || (int) $user->id !== (int) $agency->owner_user_id || ! $this->hasAuthority((int) $user->id, $agency)) {
            return false;
        }

        return Auth::id() !== $user->id || app(ViewAsManager::class)->current($user) === null;
    }

    public function settings(int $agencyWorkspaceId): AgencySeoSetting
    {
        return AgencySeoSetting::query()->where('agency_workspace_id', $agencyWorkspaceId)->first()
            ?? new AgencySeoSetting(['agency_workspace_id' => $agencyWorkspaceId, 'automation_enabled' => true, 'auto_onboard' => true,
                'alert_threshold_percent' => 80, 'report_delivery' => 'manual']);
    }

    public function clientSettings(int $agencyWorkspaceId, int $businessId): AgencySeoClientSetting
    {
        return AgencySeoClientSetting::query()->firstOrNew(['agency_workspace_id' => $agencyWorkspaceId, 'business_id' => $businessId]);
    }

    /** Emergency pause (agency), per-client pause, or the master switch. */
    public function paused(int $agencyWorkspaceId, int $businessId): bool
    {
        $settings = $this->settings($agencyWorkspaceId);

        return $settings->paused_at !== null || ! $settings->automation_enabled
            || $this->clientSettings($agencyWorkspaceId, $businessId)->paused_at !== null;
    }

    /** For pipelines that know only the Business (publisher, review sender): is its managing agency holding it? */
    public function businessPaused(Business $business): bool
    {
        $agency = $this->managerFor($business);

        return $agency !== null && $this->paused((int) $agency->id, (int) $business->id);
    }

    /**
     * May an approved queue item still be sent? Items an agency put there are withdrawn once it no longer manages the
     * client, and held while that kind of publishing is Disabled. The client's own items are not judged here.
     */
    public function maySend(\App\Models\GbpPublishItem $item, Business $business): bool
    {
        $post = DB::table('agency_seo_contents')->where('business_id', $business->id)->where('published_ref', 'gbp:'.$item->uid)->value('agency_workspace_id');
        $task = $post !== null ? null : \App\Models\AgencySeoTask::query()->where('business_id', $business->id)->where('action_type', 'gbp_item')
            ->where('subject', $item->uid)->where('approved_by_user_id', $item->approved_by_user_id)->latest('id')->first();
        $agencyId = $post ?? $task?->agency_workspace_id;
        if ($agencyId === null) {
            // Approved straight from the agency's SEO board: no task or calendar record, but the agency's rules apply.
            // Authority is only looked up when those rules would actually hold the item.
            $manager = $this->agencyFor($business);
            if ($manager === null || $item->approved_by_user_id === null) {
                return true;
            }
            $key = $item->kind === \App\Models\GbpPublishItem::KIND_REVIEW_REPLY ? 'review_reply' : 'gbp_post';
            $held = \App\Library\GbpAutopilot\GbpSettings::mode((int) $manager->id, (int) $business->id) === \App\Library\GbpAutopilot\GbpSettings::MANUAL
                || $this->decision((int) $manager->id, (int) $business->id, $key) === Permissions::DISABLED;

            return ! $held || ! $this->hasAuthority((int) $item->approved_by_user_id, $manager);
        }
        if ($this->relationship((int) $agencyId, $business) === null) {
            \App\Models\GbpPublishItem::query()->whereKey($item->id)->where('status', \App\Models\GbpPublishItem::STATUS_APPROVED)
                ->update(['status' => \App\Models\GbpPublishItem::STATUS_DRAFT, 'approved_at' => null, 'approved_by_user_id' => null]);

            return false;
        }

        if (\App\Library\GbpAutopilot\GbpSettings::mode((int) $agencyId, (int) $business->id) === \App\Library\GbpAutopilot\GbpSettings::MANUAL) {
            return false;
        }
        // An item Autopilot approved goes only while its authorization still stands.
        $task ??= $this->contentTask($item, $business);
        if (isset($task?->payload['autopilot']) && ! app(\App\Library\GbpAutopilot\Authorizations::class)->stands((int) $task->payload['autopilot'], $business)) {
            return false;
        }

        return $this->decision((int) $agencyId, (int) $business->id, $post !== null ? 'gbp_post' : (string) ($task->payload['permission'] ?? 'gbp_post')) !== Permissions::DISABLED;
    }

    /** Was this queue item approved by Autopilot rather than by a person? */
    public function autopilotApproved(\App\Models\GbpPublishItem $item, Business $business): bool
    {
        $task = \App\Models\AgencySeoTask::query()->where('business_id', $business->id)->where('action_type', 'gbp_item')
            ->where('subject', $item->uid)->latest('id')->first() ?? $this->contentTask($item, $business);

        return isset($task?->payload['autopilot']);
    }

    private function contentTask(\App\Models\GbpPublishItem $item, Business $business): ?\App\Models\AgencySeoTask
    {
        $uid = DB::table('agency_seo_contents')->where('business_id', $business->id)->where('published_ref', 'gbp:'.$item->uid)->value('uid');

        return $uid === null ? null : \App\Models\AgencySeoTask::query()->where('business_id', $business->id)
            ->where('action_type', 'content')->where('subject', $uid)->latest('id')->first();
    }

    /**
     * Review requests an agency switched on stop going out while it has that automation Disabled. Requests the
     * business switched on itself are its own.
     */
    public function reviewRequestsHeld(Business $business): bool
    {
        $agencyIds = DB::table('agency_seo_tasks')->where('business_id', $business->id)->where('action_type', 'review_policy')
            ->whereIn('status', [TaskStatus::Completed->value, TaskStatus::Verified->value])->pluck('agency_workspace_id');

        foreach ($agencyIds as $agencyId) {
            if ($this->relationship((int) $agencyId, $business) !== null
                && $this->decision((int) $agencyId, (int) $business->id, 'customer_messaging') === Permissions::DISABLED) {
                return true;
            }
        }

        return false;
    }

    public function decision(int $agencyWorkspaceId, int $businessId, string $key): string
    {
        return Permissions::decide($key, $this->settings($agencyWorkspaceId)->policies,
            $this->clientSettings($agencyWorkspaceId, $businessId)->policies);
    }
}
