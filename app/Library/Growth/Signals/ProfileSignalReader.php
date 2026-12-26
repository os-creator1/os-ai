<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Google Business Profile problems, from the stored mirror of each bound location. */
final class ProfileSignalReader extends SignalReader
{
    public function domain(): string
    {
        return 'profile';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::GoogleBusinessProfileModule;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $rows = DB::table('business_google_locations')
            ->where('business_id', $business->id)
            ->whereNotNull('last_synced_at')
            ->limit(500)
            ->get(['uid', 'business_location_id', 'has_voice_of_merchant', 'duplicate_of_resource_name']);

        $facts->population('problems', $rows->count());

        foreach ($rows as $row) {
            // Null means Google did not say; only an explicit "no" is a finding.
            if (($row->has_voice_of_merchant !== null && ! $row->has_voice_of_merchant) || $row->duplicate_of_resource_name !== null) {
                $facts->hit('problems', $row->business_location_id, $row->uid);
            }
        }
    }
}
