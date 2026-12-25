<?php

namespace App\Library\GbpAutopilot;

use App\Enums\GoogleBusinessProfile\GoogleOperationType;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\GbpPublishing\Contracts\GbpPublishingClient;
use App\Library\GbpPublishing\GbpResourceName;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileConnectionManager;
use App\Library\GoogleBusinessProfilePerformance\GoogleBusinessProfilePerformanceReader as Reader;
use App\Library\GoogleBusinessProfilePerformance\GoogleBusinessProfilePerformanceSummary as Summary;
use App\Models\Business;
use App\Models\GbpPublishItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Google Business Profile figures for one month of a report, read from Google when the report is opened.
 *
 * Google's API policy: nothing here is written into the report record or any other table. The result is held at most an
 * hour, encrypted, so reloading a page does not call Google again. By default only Google's own daily values are
 * shown; monthly sums and comparisons are behind gbp_autopilot.report.totals, and then a total exists only when Google
 * reported every day of the month.
 */
final class Performance
{
    private const CACHE_MINUTES = 60;

    private const METRICS = [
        'impressions' => ['Profile views on Search and Maps', Reader::IMPRESSION_METRICS],
        'search' => ['Views on Google Search', ['BUSINESS_IMPRESSIONS_DESKTOP_SEARCH', 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH']],
        'website' => ['Website clicks', ['WEBSITE_CLICKS']],
        'calls' => ['Calls', ['CALL_CLICKS']],
        'directions' => ['Direction requests', ['BUSINESS_DIRECTION_REQUESTS']],
    ];

    /** Google's metric name => column label, for the daily table. */
    private const DAILY = [
        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH' => 'Search (desktop)', 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH' => 'Search (mobile)',
        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS' => 'Maps (desktop)', 'BUSINESS_IMPRESSIONS_MOBILE_MAPS' => 'Maps (mobile)',
        'WEBSITE_CLICKS' => 'Website clicks', 'CALL_CLICKS' => 'Calls', 'BUSINESS_DIRECTION_REQUESTS' => 'Directions',
    ];

    public function __construct(
        private readonly ProfileAudit $audit,
        private readonly Reader $reader,
        private readonly GbpPublishingClient $reviews,
        private readonly \App\Library\AgencySeo\Gbp\GbpProfileClient $profiles,
        private readonly GoogleBusinessProfileConnectionManager $connections,
    ) {}

    /** @return array<string, mixed>|null null when the business has no connected, verified profile */
    public function month(Business $business, CarbonImmutable|\Carbon\Carbon $month): ?array
    {
        $start = CarbonImmutable::parse($month->toDateString(), 'UTC')->startOfMonth();
        if (($raw = $this->read($business, $start)) === null) {
            return null;
        }
        $series = $raw['series'];
        $previous = $start->subMonthNoOverflow();
        $totals = (bool) config('gbp_autopilot.report.totals');

        // Google's own daily values, exactly as supplied.
        $daily = [];
        for ($day = $start; $series !== null && $day <= $start->endOfMonth(); $day = $day->addDay()) {
            $values = [];
            foreach (self::DAILY as $metric => $label) {
                $values[$metric] = $series[$metric][$day->toDateString()] ?? null;
            }
            if (array_filter($values, fn ($v) => $v !== null) !== []) {
                $daily[] = ['date' => $day->toDateString(), 'values' => $values];
            }
        }

        $rows = [];
        foreach ($totals ? self::METRICS : [] as $key => [$label, $metrics]) {
            $rows[] = ['key' => $key, 'label' => $label,
                'current' => $series === null ? null : Summary::total($series, $metrics, $start, $start->endOfMonth()->startOfDay()),
                'previous' => $series === null ? null : Summary::total($series, $metrics, $previous, $start->subDay())];
        }
        $received = function (CarbonImmutable $from) use ($raw, $totals): ?string {
            $dates = $raw['review_dates'];
            if (! $totals || $dates === null) {
                return null;
            }
            $n = count(array_filter($dates, fn (string $d): bool => CarbonImmutable::parse($d) >= $from && CarbonImmutable::parse($d) < $from->addMonthNoOverflow()));
            // Only the newest 50 are read; when they do not reach back far enough the count is a floor.
            $truncated = $raw['review_reads'] >= 50 && $dates !== [] && CarbonImmutable::parse(min($dates)) >= $from;

            return $truncated ? 'at least '.$n : (string) $n;
        };

        return [
            'available' => $series !== null || $raw['summary'] !== null,
            'totals' => $totals,
            'metrics' => $rows,
            'daily_labels' => self::DAILY,
            'daily' => $daily,
            'rating' => $raw['summary']['average'] ?? null,
            'review_count' => $raw['summary']['count'] ?? null,
            'reviews_received' => $received($start),
            'reviews_received_previous' => $received($previous),
            'unanswered' => GbpPublishItem::query()->where('business_id', $business->id)->where('kind', GbpPublishItem::KIND_REVIEW_REPLY)
                ->where('status', GbpPublishItem::STATUS_DRAFT)->count(),
            'read_at' => $raw['read_at'],
        ];
    }

    /** What Google returned, held at most an hour and encrypted. Nothing derived from it is kept. */
    private function read(Business $business, CarbonImmutable $start): ?array
    {
        if (($pair = $this->audit->writable($business)) === null) {
            return null;
        }
        [$connection, $binding] = $pair;
        $key = 'gbp-report:v2:'.$business->id.':'.$binding->id.':'.$connection->id.':'.$start->format('Y-m');
        try {
            $held = Cache::get($key);
            if (is_string($held)) {
                return (array) json_decode(Crypt::decryptString($held), true);
            }
        } catch (Throwable) {
            Cache::forget($key);
        }

        $location = (string) $binding->provider_location_resource_name;
        $parent = GbpResourceName::location((string) $binding->provider_account_resource_name, $location);
        $previous = $start->subMonthNoOverflow();
        $end = $start->endOfMonth()->startOfDay();
        $series = $summary = $recent = null;
        try {
            [$series, $summary, $recent] = $this->audit->operate($connection, $binding, GoogleOperationType::MetricsSynced, 'Reading figures for a monthly report',
                function (string $token) use ($location, $parent, $previous, $start, $end): array {
                    $try = function (\Closure $read): mixed {
                        try {
                            return $read();
                        } catch (Throwable) {
                            return null;
                        }
                    };

                    return [
                        $try(fn () => $this->reader->dailyMetrics($token, $location, config('gbp_autopilot.report.totals') ? $previous : $start, $end)),
                        $parent === null ? null : $try(fn () => $this->profiles->reviewSummary($token, $parent)),
                        $parent === null ? null : $try(fn () => $this->reviews->recentReviews($token, $parent, 50)),
                    ];
                });
        } catch (Throwable $e) {
            Log::warning('Google report figures could not be read.', ['business_id' => $business->id, 'exception' => $e::class]);
        }

        $dates = $recent === null ? null : array_values(array_filter(array_map(fn ($r) => $r->createdAt, $recent)));
        $raw = ['series' => $series, 'summary' => $summary === null ? null : (array) $summary,
            'review_reads' => count($recent ?? []), 'review_dates' => $recent !== null && $recent !== [] && $dates === [] ? null : $dates,
            'read_at' => now()->toDayDateTimeString()];
        if ($series !== null || $summary !== null) {
            Cache::put($key, Crypt::encryptString((string) json_encode($raw)), now()->addMinutes(self::CACHE_MINUTES));
        }

        return $raw;
    }

    /** For a stored report: the same figures, still read live and not saved with it. */
    public static function forReport(\App\Models\AgencySeoReportRecord $report): ?array
    {
        $agency = \App\Models\Workspace::query()->find($report->agency_workspace_id);
        $business = Business::query()->find($report->business_id);

        return $agency === null || $business === null ? null
            : app(self::class)->section($agency, $business, CarbonImmutable::createFromFormat('!Y-m', $report->month, 'UTC'));
    }

    /** The section a report view or PDF shows: the figures above plus the stored-scan competitor comparison. */
    public function section(\App\Models\Workspace $agency, Business $business, CarbonImmutable|\Carbon\Carbon $month): ?array
    {
        $figures = $this->month($business, $month);
        if ($figures === null) {
            return null;
        }
        $compare = app(Insights::class)->competitors($agency, $business);

        return $figures + ['competitors' => array_values(array_map(fn (array $c): array => ['name' => $c['name'],
            'rating' => $c['rating'] ?? null, 'reviews' => $c['reviews'] ?? null], array_slice($compare['competitors'], 0, 5))),
            'own' => $compare['own'], 'recommendations' => array_slice($compare['gaps'], 0, 4)];
    }
}
