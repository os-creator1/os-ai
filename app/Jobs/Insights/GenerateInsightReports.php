<?php

declare(strict_types=1);

namespace App\Jobs\Insights;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Insights\InsightReportService;
use App\Models\Business;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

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

    public function handle(InsightReportService $reports, EntitlementManager $entitlements): void
    {
        $business = Business::query()->find($this->businessId);
        $workspace = $business?->workspace;

        if (! config('business_insights.enabled', false) || $workspace === null
            || ! $entitlements->decide($workspace, $business, PlatformFeature::AiCooBasic->value, 0)->allowed) {
            return;
        }

        foreach (InsightReportService::PERIODS as $period) {
            $reports->ensure($business, $period);
        }

        // Late data (backdated payments, corrected outcomes) reaches recently stored reports.
        $reports->refreshRecent($business);
    }
}
