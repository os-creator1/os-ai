<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\GeoTrends;

/**
 * Which clients are losing ground, judged only on the map-grid scans MotionGrove bought and measured itself (not on
 * Google's profile data, which may not be compared over time here). No scan, no verdict.
 */
final class Declines
{
    /** A drop of this many points in the share of grid points showing the business in the top three. */
    private const DROP = 10;

    /** @param  list<int>  $businessIds
     *  @return list<int> */
    public function businessIds(array $businessIds): array
    {
        return array_values(array_filter(array_map('intval', $businessIds), function (int $id): bool {
            foreach (GeoTrends::series($id, 2) as $scans) {
                if (count($scans) === 2 && ($scans[0]['summary']['top3'] ?? 0) - ($scans[1]['summary']['top3'] ?? 0) >= self::DROP) {
                    return true;
                }
            }

            return false;
        }));
    }
}
