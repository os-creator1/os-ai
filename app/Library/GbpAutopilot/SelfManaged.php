<?php

namespace App\Library\GbpAutopilot;

use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Library\GbpPublishing\GbpPublishingEligibility;
use App\Library\Workspace\BusinessRouteAccess;
use App\Library\Workspace\WorkspaceManagementAuthority;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\GbpAutomationSetting;
use App\Models\User;
use App\Models\Workspace;

/**
 * A business that manages its own Google profile uses the same queue, runner and authorizations as an agency client,
 * with its own workspace as the managing workspace. It is opt-in (a saved mode row), needs the Google Business Profile
 * entitlement, and stops the moment an agency takes the business on. The "link" is never stored and has id 0.
 */
final class SelfManaged
{
    public const PERMISSION = 'manage_google_business_profile';

    public function __construct(private readonly GbpPublishingEligibility $eligibility) {}

    /** May this business manage itself at all (entitled, active, no managing agency)? */
    public function available(Business $business): bool
    {
        return $this->eligibility->allows($business) && ! AgencyClientWorkspaceRelationship::query()
            ->where('client_workspace_id', $business->workspace_id)->where('status', AgencyClientRelationshipStatus::Active->value)->exists();
    }

    public function enrolled(Business $business): bool
    {
        return GbpAutomationSetting::query()->where('agency_workspace_id', $business->workspace_id)->where('business_id', $business->id)->exists();
    }

    public function link(Business $business): ?AgencyClientWorkspaceRelationship
    {
        if (! $this->enrolled($business) || ! $this->available($business)) {
            return null;
        }
        $link = new AgencyClientWorkspaceRelationship;
        $link->forceFill(['id' => 0, 'agency_workspace_id' => $business->workspace_id, 'client_workspace_id' => $business->workspace_id,
            'status' => AgencyClientRelationshipStatus::Active->value]);

        return $link;
    }

    public static function is(?AgencyClientWorkspaceRelationship $link): bool
    {
        return $link !== null && (int) $link->id === 0;
    }

    /** @return \Illuminate\Support\Collection<int, Business> the workspace's enrolled, still-eligible businesses */
    public function businesses(Workspace $workspace): \Illuminate\Support\Collection
    {
        $ids = GbpAutomationSetting::query()->where('agency_workspace_id', $workspace->id)->pluck('business_id');

        return Business::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->orderBy('id')->get()
            ->filter(fn (Business $b): bool => $this->available($b))->values();
    }

    /** The owner, or a member who may use one of these businesses and may manage its Google profile. */
    public function hasAuthority(int $userId, Workspace $workspace): bool
    {
        $businesses = $this->businesses($workspace);
        $user = User::query()->find($userId);
        if ($user === null || $businesses->isEmpty() || ! $workspace->is_active) {
            return false;
        }
        if ((int) $workspace->owner_user_id === $userId) {
            return true;
        }

        return app(WorkspaceManagementAuthority::class)->allows($user, $workspace, self::PERMISSION)
            && $businesses->contains(fn (Business $b): bool => app(BusinessRouteAccess::class)->actorMayUseBusiness($user, $b));
    }
}
