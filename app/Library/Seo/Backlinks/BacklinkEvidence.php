<?php

namespace App\Library\Seo\Backlinks;

use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkVenue;

/**
 * Location-safe reading of a venue's relationship evidence. A venue can be shared by several Locations, so the stored
 * evidence list is business-wide data: every entry carries the Location it came from (`loc`, absent for business-level
 * entries such as "You added this venue"), and a reader only ever sees the entries its Location access allows.
 */
final class BacklinkEvidence
{
    /**
     * @param  list<int>|null  $allowedLocationIds  null = no Location restriction
     * @return list<string>
     */
    public static function labels(SeoBacklinkVenue $venue, ?array $allowedLocationIds): array
    {
        $labels = [];

        foreach ((array) $venue->relationship_evidence as $entry) {
            if (! is_array($entry) || (string) ($entry['label'] ?? '') === '') {
                continue;
            }

            $loc = $entry['loc'] ?? null;

            if ($loc === null || $allowedLocationIds === null || in_array((int) $loc, $allowedLocationIds, true)) {
                $labels[] = (string) $entry['label'];
            }
        }

        return $labels;
    }

    /**
     * The only entries safe to bake into stored text (a draft). Stored text outlives any change of a venue's Locations, so it
     * carries business-level history only: never an entry bound to a Location, and never the owner's own "you added" note.
     *
     * @return list<string>
     */
    public static function storableLabels(SeoBacklinkVenue $venue): array
    {
        $labels = [];

        foreach ((array) $venue->relationship_evidence as $entry) {
            if (is_array($entry) && ($entry['loc'] ?? null) === null && ($entry['kind'] ?? '') !== 'owner_added' && (string) ($entry['label'] ?? '') !== '') {
                $labels[] = (string) $entry['label'];
            }
        }

        return $labels;
    }

    /** @return list<int> the Locations the venue's own data comes from (its Location and every located evidence entry) */
    public static function evidenceLocations(SeoBacklinkVenue $venue): array
    {
        $ids = $venue->location_id === null ? [] : [(int) $venue->location_id];

        foreach ((array) $venue->relationship_evidence as $entry) {
            if (is_array($entry) && ($entry['loc'] ?? null) !== null) {
                $ids[] = (int) $entry['loc'];
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return list<int> every Location this venue's data touches (own Location, evidence and its opportunities) */
    public static function footprint(SeoBacklinkVenue $venue): array
    {
        $ids = [];

        if ($venue->location_id !== null) {
            $ids[] = (int) $venue->location_id;
        }

        foreach ((array) $venue->relationship_evidence as $entry) {
            if (is_array($entry) && ($entry['loc'] ?? null) !== null) {
                $ids[] = (int) $entry['loc'];
            }
        }

        $ids = array_merge($ids, SeoBacklinkOpportunity::query()->where('venue_id', $venue->id)->whereNotNull('location_id')->distinct()->pluck('location_id')->map(fn ($i) => (int) $i)->all());

        return array_values(array_unique($ids));
    }

    /** The single Location a venue belongs to, or null when its evidence spans several (shared) or none. @param list<array<string, mixed>> $evidence */
    public static function locationOf(array $evidence): ?int
    {
        $ids = [];

        foreach ($evidence as $entry) {
            if (is_array($entry) && ($entry['loc'] ?? null) !== null) {
                $ids[(int) $entry['loc']] = true;
            }
        }

        return count($ids) === 1 ? (int) array_key_first($ids) : null;
    }
}
