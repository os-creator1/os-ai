<?php

namespace App\Library\AgencySeo;

use App\Enums\Business\BusinessStatus;
use App\Enums\Workspace\AgencyClientRelationshipStatus;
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

        return AgencyClientWorkspaceRelationship::query()
            ->where('agency_workspace_id', $agencyWorkspaceId)
            ->where('client_workspace_id', $business->workspace_id)
            ->where('status', AgencyClientRelationshipStatus::Active->value)
            ->first();
    }

    /** The agency managing this Business now, or null. */
    public function agencyFor(Business $business): ?Workspace
    {
        $link = AgencyClientWorkspaceRelationship::query()->where('client_workspace_id', $business->workspace_id)
            ->where('status', AgencyClientRelationshipStatus::Active->value)->first();

        return $link?->agencyWorkspace;
    }

    public function eligible(Workspace $agency): bool
    {
        return $this->relationships->agencyWorkspaceHasManagementEligibility($agency);
    }

    public function hasAuthority(int $userId, Workspace $agency): bool
    {
        return $this->relationships->actorHasAgencyAuthority($userId, $agency) && $this->eligible($agency);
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
        $agency = $this->agencyFor($business);

        return $agency !== null && $this->paused((int) $agency->id, (int) $business->id);
    }

    public function decision(int $agencyWorkspaceId, int $businessId, string $key): string
    {
        return Permissions::decide($key, $this->settings($agencyWorkspaceId)->policies,
            $this->clientSettings($agencyWorkspaceId, $businessId)->policies);
    }
}
