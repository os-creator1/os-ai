<?php

namespace App\Library\Seo\Rank;

use Illuminate\Support\Facades\DB;

/** How often an agency's client has its tracked searches checked: weekly unless the agency set otherwise. */
final class AgencyRankCadence
{
    public const DEFAULT_DAYS = 7;

    public const CHOICES = [1 => 'Daily', 7 => 'Weekly', 14 => 'Every two weeks', 30 => 'Monthly'];

    public static function days(int $agencyWorkspaceId, int $businessId): int
    {
        $days = (int) DB::table('agency_seo_client_settings')->where('agency_workspace_id', $agencyWorkspaceId)
            ->where('business_id', $businessId)->value('rank_cadence_days');

        return isset(self::CHOICES[$days]) ? $days : self::DEFAULT_DAYS;
    }
}
