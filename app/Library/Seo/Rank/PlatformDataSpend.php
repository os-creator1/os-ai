<?php

namespace App\Library\Seo\Rank;

use App\Library\Seo\SeoConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The platform pays one DataForSEO account. Rank checks live in the rank ledger; map grids and keyword/competitor
 * research are recorded elsewhere. This adds them in, so the workspace and platform ceilings cover all of it.
 */
final class PlatformDataSpend
{
    public static function beyondRankLedger(CarbonImmutable $now, ?int $workspaceId = null, bool $today = false): int
    {
        $from = $today ? $now->utc()->startOfDay() : $now->utc()->startOfMonth();

        return (int) DB::table('agency_seo_geo_scans')->where('created_at', '>=', $from)
            ->when($workspaceId !== null, fn ($q) => $q->where('agency_workspace_id', $workspaceId))
            ->sum(DB::raw('coalesce(actual_micros, reserved_micros)'))
            + (int) DB::table('agency_seo_spend')->where('created_at', '>=', $from)->where('status', '!=', 'released')
                ->whereIn('kind', ['keyword_research', 'competitor_research', 'geo_scan', 'geo_schedule'])
                ->when($workspaceId !== null, fn ($q) => $q->where('agency_workspace_id', $workspaceId))->sum('micros');
    }

    /** Why the platform may not buy another $micros of provider data for this agency now, or null. */
    public static function refusal(int $workspaceId, int $micros): ?string
    {
        $now = CarbonImmutable::now('UTC');
        $config = app(SeoConfig::class);
        $ledger = fn () => DB::table('seo_rank_provider_ledger')->where('status', '!=', 'released');
        $sum = DB::raw('coalesce(actual_micros, reserved_micros)');

        return match (true) {
            (int) $ledger()->where('workspace_id', $workspaceId)->where('usage_month', $now->format('Y-m'))->sum($sum)
                + self::beyondRankLedger($now, $workspaceId) + $micros > $config->rankWorkspaceMonthlyCapMicros() => 'The platform monthly data limit for this agency would be exceeded.',
            (int) $ledger()->where('usage_day', $now->toDateString())->sum($sum)
                + self::beyondRankLedger($now, null, true) + $micros > $config->rankGlobalDailyCapMicros() => 'The platform daily data limit would be exceeded.',
            (int) $ledger()->where('usage_month', $now->format('Y-m'))->sum($sum)
                + self::beyondRankLedger($now) + $micros > $config->rankGlobalMonthlyCapMicros() => 'The platform monthly data limit would be exceeded.',
            default => null,
        };
    }
}
