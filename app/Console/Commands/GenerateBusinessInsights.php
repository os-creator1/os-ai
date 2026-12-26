<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Business\BusinessStatus;
use App\Jobs\Insights\GenerateInsightReports;
use App\Library\Insights\InsightReportService;
use App\Models\Business;
use App\Models\BusinessInsightReport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Hourly: queue aggregation for each active Business whose local morning has
 * arrived and that the job has not handled today, and prune old rows. A stored
 * report is not proof of that: a page visit can create one before the job runs.
 */
class GenerateBusinessInsights extends Command
{
    protected $signature = 'insights:generate {--limit= : most Businesses queued in one run}';

    protected $description = 'Queue daily, weekly and monthly business insight aggregation';

    public function handle(InsightReportService $reports): int
    {
        if (! config('business_insights.enabled', false)) {
            $this->info('Business insights are disabled.');

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now();
        $fromHour = max(0, min(23, (int) config('business_insights.reports.generate_from_hour', 6)));
        $limit = max(1, (int) ($this->option('limit') ?: config('business_insights.reports.sweep_limit', 500)));
        $queued = 0;

        Business::query()->where('status', BusinessStatus::Active->value)->select(['id', 'timezone'])
            ->chunkById(200, function ($businesses) use ($reports, $now, $fromHour, $limit, &$queued) {
                $due = [];

                foreach ($businesses as $business) {
                    $zone = InsightReportService::timezone($business);
                    [, $start] = $reports->window(InsightReportService::DAILY, $zone, $now);

                    if ($now->setTimezone($zone)->hour >= $fromHour) {
                        $due[GenerateInsightReports::handledKey((int) $business->id, $start->toDateString())] = (int) $business->id;
                    }
                }

                // One cache read per chunk, not one per Business.
                $handled = $due === [] ? [] : Cache::many(array_keys($due));

                foreach ($due as $key => $businessId) {
                    if (($handled[$key] ?? null) !== null) {
                        continue;
                    }

                    GenerateInsightReports::dispatch($businessId);

                    if (++$queued >= $limit) {
                        return false;
                    }
                }
            });

        $pruned = BusinessInsightReport::query()
            ->where('period_start', '<', $now->subDays(max(62, (int) config('business_insights.reports.retention_days', 400)))->toDateString())
            ->limit(1000)
            ->delete();

        $this->info("Queued {$queued} Business(es); pruned {$pruned} old report(s).");

        return self::SUCCESS;
    }
}
