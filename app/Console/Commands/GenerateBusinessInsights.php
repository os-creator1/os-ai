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

/**
 * Hourly: queue aggregation for each active Business whose local morning has
 * arrived and whose report for yesterday does not exist yet, and prune old rows.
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
                // One existence query per chunk, not one per Business.
                $have = BusinessInsightReport::query()
                    ->whereIn('business_id', $businesses->pluck('id'))
                    ->where('period', InsightReportService::DAILY)
                    ->where('period_start', '>=', $now->subDays(3)->toDateString())
                    ->get(['business_id', 'period_start'])
                    ->map(fn ($r) => $r->business_id . '|' . substr((string) $r->period_start, 0, 10))
                    ->flip();

                foreach ($businesses as $business) {
                    $zone = InsightReportService::timezone($business);
                    [, $start] = $reports->window(InsightReportService::DAILY, $zone, $now);

                    if ($now->setTimezone($zone)->hour < $fromHour || $have->has($business->id . '|' . $start->toDateString())) {
                        continue;
                    }

                    GenerateInsightReports::dispatch((int) $business->id);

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
