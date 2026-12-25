<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\AgencySeo\GeoScanner;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Competitor movement in the map scans already stored (the last 30 days against
 * the 60 before). Nothing is scanned or bought here.
 */
final class MarketSignalReader extends SignalReader
{
    public function domain(): string
    {
        return 'market';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::SeoRankTracking;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        [$recent, $recentPoints] = $this->shares($business, $now->subDays(30), $now);
        [$earlier, $earlierPoints] = $this->shares($business, $now->subDays(90), $now->subDays(30));
        $min = $this->limits->get('min_scan_points');
        $facts->population('competitor_advance', min($recentPoints, $earlierPoints));

        if ($recentPoints < $min || $earlierPoints < $min) {
            return;
        }

        $movers = [];

        foreach ($recent as $name => $hits) {
            $share = (int) round($hits * 100 / $recentPoints);
            $before = (int) round(($earlier[$name] ?? 0) * 100 / $earlierPoints);

            if ($share - $before >= $this->limits->get('competitor_rise_points')) {
                $movers[] = ['name' => mb_substr((string) $name, 0, 120), 'previous_percent' => $before, 'current_percent' => $share];
            }
        }

        usort($movers, fn (array $a, array $b) => ($b['current_percent'] - $b['previous_percent']) <=> ($a['current_percent'] - $a['previous_percent']));

        if ($movers !== []) {
            $facts->put('competitor_advance', 0, ['count' => count($movers), 'competitors' => array_slice($movers, 0, 3), 'window_days' => 30, 'uids' => []]);
        }
    }

    /** @return array{0: array<string, int>, 1: int} top-three appearances per competitor, and scan points looked at */
    private function shares(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('agency_seo_geo_points as p')
            ->join('agency_seo_geo_scans as s', 's.id', '=', 'p.scan_id')
            ->where('s.business_id', $business->id)
            ->where('s.status', 'completed')
            ->where('s.completed_at', '>=', $from)
            ->where('s.completed_at', '<', $to)
            ->where('p.status', '!=', 'unavailable')
            ->orderByDesc('p.id')
            ->limit(self::ROW_CAP)
            ->pluck('p.competitors');

        $count = [];
        // A scan stores the whole top three, so the Business's own listing is in it.
        $own = GeoScanner::fold($business->name);
        $host = GeoScanner::host($business->website_url);

        foreach ($rows as $json) {
            foreach ((array) json_decode((string) $json, true) as $item) {
                $isOwn = ($own !== '' && GeoScanner::fold($item['name'] ?? '') === $own)
                    || ($host !== null && GeoScanner::host($item['domain'] ?? null) === $host);

                if (! $isOwn && ($item['position'] ?? 9) <= 3 && ($item['name'] ?? '') !== '') {
                    $count[$item['name']] = ($count[$item['name']] ?? 0) + 1;
                }
            }
        }

        return [$count, $rows->count()];
    }
}
