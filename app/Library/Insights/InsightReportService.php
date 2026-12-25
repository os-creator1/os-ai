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
 * periods are stored, and recently ended ones are recomputed so late data
 * (a backdated payment, a corrected outcome) is reflected, with a version
 * number. Nothing is ever sent anywhere.
 */
class InsightReportService
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const PERIODS = [self::DAILY, self::WEEKLY, self::MONTHLY];

    /** Periods that ended this recently are recomputed; older ones are settled. */
    public const RECALCULATE_DAYS = 45;

    public const MAX_RANGE_DAYS = 366;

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
        $payload = $this->payload($business, $period, $previous, $start, $end);

        // A concurrent builder may have won the unique key; either row is the same truth.
        DB::table('business_insight_reports')->insertOrIgnore([
            'uid' => uniqid('', true),
            'business_id' => $business->id,
            'period' => $period,
            'period_start' => $start->toDateString(),
            'period_end' => $end->subDay()->toDateString(),
            'timezone' => $zone,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'data_hash' => self::hash($payload),
            'generated_at' => $now,
            'checked_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->stored($business, $period, $now);
    }

    /**
     * Recompute one stored report from today's data. Returns true when the
     * figures changed, which bumps the version and records what moved.
     */
    public function recalculate(Business $business, BusinessInsightReport $report, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        // The stored timezone defines the period: changing the setting later must not move old boundaries.
        $start = CarbonImmutable::parse(substr((string) $report->period_start, 0, 10), $report->timezone)->startOfDay();
        [$previous, $end] = match ($report->period) {
            self::DAILY => [$start->subDay(), $start->addDay()],
            self::WEEKLY => [$start->subWeek(), $start->addWeek()],
            default => [$start->subMonthNoOverflow(), $start->addMonthNoOverflow()],
        };
        $payload = $this->payload($business, $report->period, $previous, $start, $end);
        $hash = self::hash($payload);

        if ($hash === $report->data_hash) {
            $report->forceFill(['checked_at' => $now])->save();

            return false;
        }

        $revisions = (array) ($report->revisions ?? []);
        $revisions[] = [
            'version' => (int) $report->version,
            'replaced_at' => $now->toIso8601String(),
            'changed' => self::changed((array) $report->payload, $payload),
        ];

        $report->forceFill([
            'payload' => $payload,
            'data_hash' => $hash,
            'version' => (int) $report->version + 1,
            'revisions' => array_slice($revisions, -10),
            'generated_at' => $now,
            'checked_at' => $now,
        ])->save();

        return true;
    }

    /** Recompute this Business's recently ended reports that have not been checked in the last 20 hours. */
    public function refreshRecent(Business $business, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        return BusinessInsightReport::query()
            ->where('business_id', $business->id)
            ->where('period_end', '>=', $now->subDays(self::RECALCULATE_DAYS)->toDateString())
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', $now->subHours(20)))
            // Least recently checked first, so every recent report is reached over successive days.
            ->orderByRaw('checked_at IS NOT NULL, checked_at')
            ->orderByDesc('period_end')
            ->limit(20)
            ->get()
            ->filter(fn (BusinessInsightReport $r) => $this->recalculate($business, $r, $now))
            ->count();
    }

    /**
     * Any date range, computed on request (never stored): the range, the equal
     * period before it, and the same dates a year earlier when the Business was
     * already recording then.
     *
     * @param  CarbonImmutable  $from  first local day
     * @param  CarbonImmutable  $to    last local day, inclusive
     */
    public function range(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $zone = self::timezone($business);
        $start = CarbonImmutable::parse($from->toDateString(), $zone)->startOfDay();
        $end = CarbonImmutable::parse($to->toDateString(), $zone)->startOfDay()->addDay();
        $days = (int) round($start->diffInDays($end));

        if ($days < 1 || $days > self::MAX_RANGE_DAYS) {
            throw new \InvalidArgumentException('A custom range must be between 1 and ' . self::MAX_RANGE_DAYS . ' days.');
        }

        $collect = fn (CarbonImmutable $a, CarbonImmutable $b) => $this->metrics->collect($business, $this->stamp($a), $this->stamp($b));
        $payload = ['current' => $collect($start, $end), 'previous' => $collect($start->subDays($days), $start)];
        $lastYear = $start->subYearNoOverflow();

        if ($this->recordingSince($business)?->lte($this->stamp($lastYear))) {
            $payload['year_ago'] = $collect($lastYear, $end->subYearNoOverflow());
        }

        return [
            'from' => $start->toDateString(),
            'to' => $end->subDay()->toDateString(),
            'timezone' => $zone,
            'days' => $days,
            'payload' => $payload,
        ];
    }

    /** The Business's earliest recorded deal, appointment or message: before it a comparison would be against nothing. */
    private function recordingSince(Business $business): ?CarbonImmutable
    {
        $dates = array_filter([
            DB::table('crm_opportunities')->where('business_id', $business->id)->min('created_at'),
            DB::table('reports')->where('business_id', $business->id)->min('created_at'),
            DB::table('business_document_payments')->where('business_id', $business->id)->min('created_at'),
        ]);

        return $dates === [] ? null : CarbonImmutable::parse(min($dates), config('app.timezone'));
    }

    private function stamp(CarbonImmutable $local): CarbonImmutable
    {
        return $local->setTimezone((string) config('app.timezone'));
    }

    private function payload(Business $business, string $period, CarbonImmutable $previous, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $payload = [
            'current' => $this->metrics->collect($business, $this->stamp($start), $this->stamp($end)),
            'previous' => $this->metrics->collect($business, $this->stamp($previous), $this->stamp($start)),
        ];

        if ($period === self::MONTHLY) {
            $payload['seasonal'] = $this->seasonal($business, $this->stamp($end));
        }

        return $payload;
    }

    /** Key order must not matter: MySQL reorders JSON object keys. */
    private static function hash(array $payload): string
    {
        $sort = function (array &$a) use (&$sort): void {
            ksort($a);
            foreach ($a as &$v) {
                if (is_array($v)) {
                    $sort($v);
                }
            }
        };
        $sort($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> "section.metric" paths that differ in the current period */
    private static function changed(array $before, array $after): array
    {
        $out = [];

        foreach ($after['current'] as $section => $metrics) {
            foreach ($metrics as $key => $value) {
                if (($before['current'][$section][$key] ?? null) != $value) {
                    $out[] = $section . '.' . $key;
                }
            }
        }

        return array_slice($out, 0, 30);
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
