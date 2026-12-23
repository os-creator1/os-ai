<?php

namespace App\Library\AgencySeo;

use App\Models\AgencySeoSetting;
use Illuminate\Support\Facades\DB;

/**
 * The agency's own spending limits on top of the platform's rank-tracking caps. Money is integer micro-USD. Spend is
 * read from the places money is recorded: the rank provider ledger, the map-grid scans and agency_seo_spend
 * (keyword research, AI content and scheduled operations).
 */
final class AgencyBudget
{
    /** @return array{actual: int, reserved: int, total: int} for one month (Y-m), optionally one client */
    public static function spend(int $agencyId, ?int $businessId = null, ?string $month = null): array
    {
        $month ??= now('UTC')->format('Y-m');
        $start = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $month, 'UTC');

        $ledger = DB::table('seo_rank_provider_ledger')->where('workspace_id', $agencyId)->where('usage_month', $month)
            ->where('status', '!=', 'released');
        $scans = DB::table('agency_seo_geo_scans')->where('agency_workspace_id', $agencyId)
            ->where('created_at', '>=', $start)->where('created_at', '<', $start->copy()->addMonth());
        if ($businessId !== null) {
            $ledger->where('business_id', $businessId);
            $scans->where('business_id', $businessId);
        }

        $other = DB::table('agency_seo_spend')->where('agency_workspace_id', $agencyId)->where('status', '!=', 'released')
            ->where('created_at', '>=', $start)->where('created_at', '<', $start->copy()->addMonth());
        if ($businessId !== null) {
            $other->where('business_id', $businessId);
        }
        $o = $other->selectRaw('coalesce(sum(case when status = \'spent\' then micros else 0 end), 0) as a, coalesce(sum(case when status = \'reserved\' then micros else 0 end), 0) as r')->first();

        $l = $ledger->selectRaw('coalesce(sum(actual_micros), 0) as a, coalesce(sum(case when actual_micros is null then reserved_micros else 0 end), 0) as r')->first();
        $s = $scans->selectRaw('coalesce(sum(actual_micros), 0) as a, coalesce(sum(case when actual_micros is null then reserved_micros else 0 end), 0) as r')->first();
        $actual = (int) $l->a + (int) $s->a + (int) $o->a;
        $reserved = (int) $l->r + (int) $s->r + (int) $o->r;

        return ['actual' => $actual, 'reserved' => $reserved, 'total' => $actual + $reserved];
    }

    /** May another $micros be spent this month for this client? A cap that is not set does not limit. */
    public static function allows(int $agencyId, int $businessId, int $micros): bool
    {
        return self::refusal($agencyId, $businessId, $micros) === null;
    }

    public static function refusal(int $agencyId, int $businessId, int $micros): ?string
    {
        $settings = AgencySeoSetting::query()->where('agency_workspace_id', $agencyId)->first();
        if ($settings?->monthly_cap_micros !== null && self::spend($agencyId)['total'] + $micros > $settings->monthly_cap_micros) {
            return 'The agency monthly SEO cap would be exceeded.';
        }

        $clientCap = DB::table('agency_seo_client_settings')->where('agency_workspace_id', $agencyId)->where('business_id', $businessId)
            ->value('monthly_cap_micros') ?? $settings?->client_monthly_cap_micros;
        if ($clientCap !== null && self::spend($agencyId, $businessId)['total'] + $micros > (int) $clientCap) {
            return 'This client\'s monthly SEO cap would be exceeded.';
        }

        return null;
    }

    public static function money(int $micros): string
    {
        return '$'.number_format($micros / 1_000_000, $micros !== 0 && abs($micros) < 100_000 ? 3 : 2);
    }
}
