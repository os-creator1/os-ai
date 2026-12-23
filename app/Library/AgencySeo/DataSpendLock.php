<?php

namespace App\Library\AgencySeo;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One gate for every "check the limits, then reserve the money" step. Rank checks take the same lock
 * (SeoRankTrackingBudget), so two workers can never both pass a ceiling that only has room for one.
 */
final class DataSpendLock
{
    public const NAME = 'seo-rank-budget-authority';

    /** Runs $work in a transaction while holding the lock. Never call a provider from inside it. */
    public static function run(\Closure $work): mixed
    {
        $lock = Cache::lock(self::NAME, 20);
        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            throw new \RuntimeException('The spending budget is busy. Nothing was bought.');
        }
        try {
            return DB::transaction($work);
        } finally {
            $lock->release();
        }
    }
}
