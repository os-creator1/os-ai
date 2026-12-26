<?php

namespace App\Library\Assistant\Tools\Support;

use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\BusinessLocation;
use Illuminate\Support\Collection;

/** Active Locations this actor can reach. */
trait SelectsLocations
{
    /** @return Collection<int, BusinessLocation> */
    protected function reachableLocations(AssistantContext $context): Collection
    {
        $ids = app(LocationAccessGuard::class)->accessibleLocationIdsForBusiness((int) $context->user->id, $context->business);

        return BusinessLocation::query()
            ->where('business_id', $context->business->id)
            ->whereIn('id', $ids)
            ->whereNull('archived_at')
            ->orderByDesc('is_primary')->orderBy('id')
            ->get();
    }

    protected function oneLocation(AssistantContext $context, ?string $name): BusinessLocation
    {
        $all = $this->reachableLocations($context);

        if ($all->isEmpty()) {
            throw new AssistantActionRefused('no_location', 'There is no location you can work with yet.');
        }

        if ($name !== null && trim($name) !== '') {
            return $all->first(fn ($l): bool => mb_strtolower((string) $l->name) === mb_strtolower(trim($name)))
                ?? throw new AssistantMissingInformation(["I couldn't find a location called \"{$name}\". Which location?"], $all->pluck('name')->take(8)->all());
        }

        if ($all->count() === 1) {
            return $all->first();
        }

        throw new AssistantMissingInformation(['Which location?'], $all->pluck('name')->take(8)->all());
    }

    protected function locationByUid(AssistantContext $context, string $uid): BusinessLocation
    {
        return $this->reachableLocations($context)->firstWhere('uid', $uid)
            ?? throw new AssistantActionRefused('location_changed', 'That location is no longer available, so nothing was changed.');
    }
}
