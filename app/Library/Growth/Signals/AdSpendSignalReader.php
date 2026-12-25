<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Advertising cost change from the synced daily figures: the last 14 full days
 * against the 14 before. Cost per conversion (Google) and cost per link click
 * (Meta) are ratios inside one ad account, so currencies are never mixed.
 */
final class AdSpendSignalReader extends SignalReader
{
    public function domain(): string
    {
        return 'adspend';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::AdsBasicVisibility;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $changes = [];
        $judged = 0;

        foreach ([
            ['Google Ads', 'google_ads_daily_metrics', 'cost_micros', 'conversions', 'conversion', 'min_ad_conversions'],
            ['Meta Ads', 'meta_ads_daily_insights', 'spend_micros', 'link_clicks', 'link click', 'min_ad_clicks'],
        ] as [$name, $table, $cost, $result, $unit, $minimum]) {
            $sum = fn (int $from, int $to) => DB::table($table)
                ->where('business_id', $business->id)
                ->where('level', 'campaign')
                ->where('metric_date', '>=', $now->subDays($from)->toDateString())
                ->where('metric_date', '<', $now->subDays($to)->toDateString())
                ->selectRaw("COALESCE(SUM({$cost}), 0) AS cost, COALESCE(SUM({$result}), 0) AS results")
                ->first();

            $current = $sum(14, 0);
            $previous = $sum(28, 14);

            if ((float) $current->results < $this->limits->get($minimum) || (float) $previous->results < $this->limits->get($minimum) || (float) $previous->cost <= 0) {
                continue;
            }

            $judged++;
            $percent = (int) round((((float) $current->cost / (float) $current->results) / ((float) $previous->cost / (float) $previous->results) - 1) * 100);

            if ($percent >= $this->limits->get('ad_cost_rise_percent')) {
                $changes[] = ['source' => $name, 'unit' => $unit, 'percent' => $percent];
            }
        }

        $facts->population('cost_rise', $judged);

        if ($changes !== []) {
            $facts->put('cost_rise', 0, ['count' => count($changes), 'changes' => $changes, 'window_days' => 14, 'uids' => []]);
        }
    }
}
