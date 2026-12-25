<?php

declare(strict_types=1);

namespace App\Jobs\Insights;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Insights\InsightReportService;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/** Builds one Business's missing aggregates and recomputes recent ones. Idempotent; sends nothing. */
class GenerateInsightReports implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $businessId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->businessId;
    }

    /** Set once a Business has been dealt with for one local day, whether or not anything was built. */
    public static function handledKey(int $businessId, string $localDate): string
    {
        return "business-insights:handled:{$businessId}:{$localDate}";
    }

    public function handle(InsightReportService $reports, EntitlementManager $entitlements): void
    {
        $business = Business::query()->find($this->businessId);

        if (! config('business_insights.enabled', false) || $business === null) {
            return;
        }

        [, $day] = $reports->window(InsightReportService::DAILY, InsightReportService::timezone($business), CarbonImmutable::now());
        $handled = self::handledKey($this->businessId, $day->toDateString());
        $workspace = $business->workspace;

        if ($workspace === null || ! $entitlements->decide($workspace, $business, PlatformFeature::AiCooBasic->value, 0)->allowed) {
            // Not to be queued again today, so it cannot crowd other Businesses out of the sweep limit.
            Cache::put($handled, true, now()->addHours(30));

            return;
        }

        foreach (InsightReportService::PERIODS as $period) {
            $reports->ensure($business, $period);
        }

        // Late data (backdated payments, corrected outcomes) reaches recently stored reports.
        $reports->refreshRecent($business);
        Cache::put($handled, true, now()->addHours(30));
    }
}
