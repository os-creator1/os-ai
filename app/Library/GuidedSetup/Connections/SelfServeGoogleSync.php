<?php

namespace App\Library\GuidedSetup\Connections;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\Google\GoogleSeoSync;
use App\Models\Business;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Reads the chosen Google property for businesses no agency is already reading for. */
final class SelfServeGoogleSync
{
    public function __construct(private readonly GoogleSeoSync $sync, private readonly AgencySeoContext $agencies)
    {
    }

    public function run(): int
    {
        if (! config('guided_setup.enabled')) {
            return 0;
        }

        $done = 0;
        $ids = DB::table('seo_google_properties')->distinct()->pluck('business_id');

        foreach (Business::query()->whereIn('id', $ids)->lazyById(50) as $business) {
            if ($this->agencies->agencyFor($business) !== null) {
                continue;
            }

            try {
                $this->sync->sync($business);
                $done++;
            } catch (Throwable $e) {
                Log::warning('Self-serve Google read failed.', ['business' => $business->id, 'exception' => $e::class]);
            }
        }

        return $done;
    }
}
