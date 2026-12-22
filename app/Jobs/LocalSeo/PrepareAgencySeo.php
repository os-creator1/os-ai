<?php

namespace App\Jobs\LocalSeo;

use App\Enums\Business\BusinessStatus;
use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Library\LocalSeo\AgencySeoRoutine;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

final class PrepareAgencySeo implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public ?int $linkId = null, public ?int $businessId = null)
    {
    }

    public function handle(AgencySeoRoutine $routine, AgencyClientRelationshipManager $relationships): void
    {
        $active = AgencyClientWorkspaceRelationship::where('status', AgencyClientRelationshipStatus::Active->value);
        if ($this->linkId === null) {
            foreach ($active->lazyById(100) as $link) {
                foreach ($link->clientWorkspace?->businesses()->where('status', BusinessStatus::Active->value)->pluck('id') ?? [] as $id) {
                    self::dispatch($link->id, $id);
                }
            }

            return;
        }

        $link = $active->find($this->linkId);
        if (! $link?->agencyWorkspace || ! $link->clientWorkspace?->is_active
            || ! $relationships->agencyWorkspaceHasManagementEligibility($link->agencyWorkspace)) {
            return;
        }

        $business = Business::where('workspace_id', $link->client_workspace_id)
            ->where('status', BusinessStatus::Active->value)->find($this->businessId);
        if ($business) {
            Cache::lock(AgencySeoRoutine::key($link->agency_workspace_id, $business).':lock', 300)
                ->get(fn () => $routine->prepare($link, $business));
        }
    }
}
