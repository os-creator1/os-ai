<?php

namespace App\Library\Seo\Backlinks;

use App\Enums\Business\BusinessStatus;
use App\Exceptions\Seo\SeoBacklinkException;
use App\Library\Seo\SeoLocationScope;
use App\Library\Workspace\LocationAccessGuard;
use App\Library\Workspace\WorkspaceManager;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkVenue;

/**
 * Business + Location access for every Backlinks read and write. The controller has already run the tenancy chain and
 * the capability gate; this re-proves it where the data is touched (and under the row lock for writes), so a queued
 * callback, a stale session or a teammate whose access changed cannot act on a record they may no longer reach.
 *
 * A record with no Location belongs to the Business as a whole; one with a Location is reachable only by an actor who may
 * reach that Location. Anything else is indistinguishable from "not found".
 */
final class BacklinkAccess
{
    public function __construct(
        private readonly WorkspaceManager $workspaceManager,
        private readonly LocationAccessGuard $locationGuard,
        private readonly SeoLocationScope $scope,
    ) {
    }

    public function lockBusiness(int $actorUserId, Business $business): Business
    {
        $locked = Business::query()->whereKey($business->id)->lockForUpdate()->first();

        if ($locked === null || $locked->status !== BusinessStatus::Active || ! $this->workspaceManager->userCanAccessBusiness($actorUserId, $locked)) {
            throw SeoBacklinkException::accessDenied();
        }

        return $locked;
    }

    public function assertCanReachLocation(int $actorUserId, Business $business, ?int $locationId): void
    {
        if ($locationId === null) {
            return;
        }

        $location = BusinessLocation::query()->where('business_id', $business->id)->find($locationId);

        if ($location === null || ! $this->locationGuard->userCanAccessLocation($actorUserId, $location)) {
            throw SeoBacklinkException::accessDenied();
        }
    }

    public function assertCanReach(int $actorUserId, Business $business, SeoBacklinkOpportunity|SeoBacklinkVenue $record): void
    {
        if ((int) $record->business_id !== (int) $business->id) {
            throw SeoBacklinkException::accessDenied();
        }

        $this->assertCanReachLocation($actorUserId, $business, $record->location_id === null ? null : (int) $record->location_id);
    }

    /** @return list<int> the Location ids this actor may see (records with no Location are always included by the caller) */
    public function accessibleLocationIds(int $actorUserId, Business $business): array
    {
        return $this->scope->accessibleLocations($actorUserId, $business)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
