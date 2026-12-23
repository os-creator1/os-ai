<?php

namespace App\Library\AgencySeo;

use App\Models\AgencySeoGeoScan;

/** Figures derived from stored scans: trend per search, who else holds the top three, and which sides of town are weak. */
final class GeoTrends
{
    /** @return array<string, list<array{date: string, summary: array<string, mixed>, size: int, radius: float}>> oldest first */
    public static function series(int $businessId, int $limit = 12, ?\DateTimeInterface $until = null): array
    {
        return self::scans($businessId, 365, $until)->groupBy('keyword')->map(fn ($scans) => $scans->take($limit)->reverse()->values()->map(fn ($s) => [
            'date' => $s->completed_at->toDateString(), 'summary' => GeoScanner::summary($s->points), 'size' => (int) $s->grid_size, 'radius' => (float) $s->radius_km,
        ])->all())->all();
    }

    /** @return list<array{name: string, top3: int, points: int}> businesses most often in the top three of the newest scans */
    public static function competitors(int $businessId): array
    {
        $count = [];
        $points = 0;
        foreach (self::scans($businessId, 60)->unique('keyword') as $scan) {
            foreach ($scan->points->where('status', '!=', 'unavailable') as $point) {
                $points++;
                $items = $point->competitors;
                foreach ((array) $items as $item) {
                    if (($item['position'] ?? 9) <= 3) {
                        $count[$item['name']] = ($count[$item['name']] ?? 0) + 1;
                    }
                }
            }
        }
        arsort($count);

        return array_map(fn ($name, $n) => ['name' => (string) $name, 'top3' => $n, 'points' => $points], array_keys(array_slice($count, 0, 10, true)), array_slice($count, 0, 10, true));
    }

    /** @return list<array{keyword: string, direction: string, visible: int, points: int, date: string}> the two weakest sides */
    public static function weakAreas(int $businessId): array
    {
        $weak = [];
        foreach (self::scans($businessId, 60)->unique('keyword') as $scan) {
            $sides = ['north' => fn ($p) => $p->lat > $scan->center_lat, 'south' => fn ($p) => $p->lat < $scan->center_lat,
                'east' => fn ($p) => $p->lng > $scan->center_lng, 'west' => fn ($p) => $p->lng < $scan->center_lng];
            foreach ($sides as $direction => $in) {
                $side = $scan->points->where('status', '!=', 'unavailable')->filter($in);
                $visible = $side->where('status', 'found')->where('position', '<=', 3)->count();
                // Fewer than one point in four in the top three, on a side with enough points to say so.
                if ($side->count() >= 3 && $visible * 4 < $side->count()) {
                    $weak[] = ['keyword' => $scan->keyword, 'direction' => $direction, 'visible' => $visible, 'points' => $side->count(), 'date' => $scan->completed_at->toDateString()];
                }
            }
        }
        usort($weak, fn ($a, $b) => $a['visible'] / $a['points'] <=> $b['visible'] / $b['points']);

        return array_slice($weak, 0, 2);
    }

    /** @param  \DateTimeInterface|null  $until  only scans completed before this, looking back $days from it */
    private static function scans(int $businessId, int $days, ?\DateTimeInterface $until = null): \Illuminate\Support\Collection
    {
        return AgencySeoGeoScan::query()->with('points')->where('business_id', $businessId)->where('status', 'completed')
            ->where('completed_at', '>=', \Illuminate\Support\Carbon::instance($until ?? now())->subDays($days))
            ->when($until !== null, fn ($q) => $q->where('completed_at', '<', $until))->orderByDesc('completed_at')->orderByDesc('id')->limit(100)->get();
    }
}
