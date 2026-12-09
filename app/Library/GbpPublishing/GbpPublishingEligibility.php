<?php

namespace App\Library\GbpPublishing;

use App\Enums\Business\BusinessStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Exceptions\Workspace\BusinessWorkspaceMismatchException;
use App\Exceptions\Workspace\WorkspaceBusinessNotFoundException;
use App\Library\Entitlement\EntitlementManager;
use App\Models\Business;
use App\Models\Workspace;

/**
 * The same eligibility the GBP mirror refresh uses (RefreshGoogleBusinessProfileMirror::stillEligible): an active
 * Business in an active Workspace that is entitled to the Google Business Profile module. A downgraded Business
 * keeps its queue but nothing is drafted or sent for it.
 */
final class GbpPublishingEligibility
{
    public function __construct(private readonly EntitlementManager $entitlements)
    {
    }

    public function allows(?Business $business): bool
    {
        if ($business === null || $business->status !== BusinessStatus::Active || $business->workspace_id === null) {
            return false;
        }

        $workspace = Workspace::query()->find($business->workspace_id);

        if ($workspace === null || ! $workspace->is_active) {
            return false;
        }

        try {
            // A scheduled run has no human actor; the actor argument is audit-only.
            return $this->entitlements->decide($workspace, $business, PlatformFeature::GoogleBusinessProfileModule->value, 0)->allowed;
        } catch (WorkspaceBusinessNotFoundException|BusinessWorkspaceMismatchException) {
            return false;
        }
    }
}
