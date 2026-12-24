<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Models\Business;
use App\Models\BusinessInsightReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stored daily / weekly / monthly aggregates in the Business's own timezone,
 * each with the same-shaped previous period for comparison. Only completed
 * periods are stored. Nothing is ever sent anywhere.
 */
class InsightReportService
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const PERIODS = [self::DAILY, self::WEEKLY, self::MONTHLY];

    public function __construct(private readonly PeriodMetrics $metrics)
    {
    }

    public static function timezone(Business $business): string
    {
        $zone = (string) ($business->timezone ?: config('app.timezone'));

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : (string) config('app.timezone');
    }

    /**
     * The most recent completed period, and the one before it, as local dates.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable} previous start, start, end (exclusive)
     */
    public function window(string $period, string $timezone, CarbonImmutable $now): array
    {
        $today = $now->setTimezone($timezone)->startOfDay();

        return match ($period) {
            self::DAILY => [$today->subDays(2), $today->subDay(), $today],
            self::WEEKLY => [$today->startOfWeek()->subWeeks(2), $today->startOfWeek()->subWeek(), $today->startOfWeek()],
            self::MONTHLY => [$today->startOfMonth()->subMonthsNoOverflow(2), $today->startOfMonth()->subMonthNoOverflow(), $today->startOfMonth()],
            default => throw new \InvalidArgumentException("Unknown report period [{$period}]."),
        };
    }

    public function stored(Business $business, string $period, CarbonImmutable $now): ?BusinessInsightReport
    {
        [, $start] = $this->window($period, self::timezone($business), $now);

        return BusinessInsightReport::query()
            ->where('business_id', $business->id)
            ->where('period', $period)
            ->where('period_start', $start->toDateString())
            ->first();
    }

    /** The stored report for the last completed period, building it once if missing. */
    public function ensure(Business $business, string $period, ?CarbonImmutable $now = null): BusinessInsightReport
    {
        $now ??= CarbonImmutable::now();

        if (($existing = $this->stored($business, $period, $now)) !== null) {
            return $existing;
        }

        $zone = self::timezone($business);
        [$previous, $start, $end] = $this->window($period, $zone, $now);
        $app = (string) config('app.timezone');
        $at = fn (CarbonImmutable $local) => $local->setTimezone($app);

        $payload = [
            'current' => $this->metrics->collect($business, $at($start), $at($end)),
            'previous' => $this->metrics->collect($business, $at($previous), $at($start)),
        ];

        if ($period === self::MONTHLY) {
            $payload['seasonal'] = $this->seasonal($business, $at($end));
        }

        // A concurrent builder may have won the unique key; either row is the same truth.
        DB::table('business_insight_reports')->insertOrIgnore([
            'uid' => uniqid('', true),
            'business_id' => $business->id,
            'period' => $period,
            'period_start' => $start->toDateString(),
            'period_end' => $end->subDay()->toDateString(),
            'timezone' => $zone,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'generated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->stored($business, $period, $now);
    }

    /** Won bookings by the month of the event, over the last two years; null until there is enough history. */
    private function seasonal(Business $business, CarbonImmutable $until): ?array
    {
        $rows = DB::table('crm_opportunities')
            ->where('business_id', $business->id)
            ->where('status', 'won')
            ->whereNotNull('event_date')
            ->where('won_at', '>=', $until->subMonths(24))
            ->where('won_at', '<', $until)
            ->limit(5000)
            ->pluck('event_date');

        if ($rows->count() < 24) {
            return null;
        }

        $months = array_fill(1, 12, 0);

        foreach ($rows as $date) {
            $months[(int) substr((string) $date, 5, 2)]++;
        }

        return ['sample' => $rows->count(), 'by_month' => $months];
    }
}
