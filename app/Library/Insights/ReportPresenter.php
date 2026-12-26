<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Growth\GrowthMoney;
use App\Models\BusinessInsightReport;

/**
 * Turns a stored report into the sections one person may read, with honest
 * comparisons: a percentage only appears when the earlier figure is big
 * enough to make one meaningful, and no difference is called significant.
 */
class ReportPresenter
{
    private const MIN_PERCENT_BASE = 5;

    /** section => metric key => [label, kind] */
    public const METRICS = [
        'crm' => [
            'new_leads' => ['New leads', 'count'],
            'new_lead_contacts' => ['People behind those leads', 'count'],
            'won' => ['Deals won', 'count'],
            'lost' => ['Deals lost', 'count'],
            'win_rate_percent' => ['Win rate', 'percent'],
            'won_value' => ['Value of deals won', 'money'],
            'average_booking_value' => ['Average booking value', 'money'],
            'median_sales_cycle_days' => ['Median sales cycle (days)', 'count'],
        ],
        'calendar' => [
            'booked' => ['Appointments booked', 'count'],
            'completed' => ['Appointments completed', 'count'],
            'no_show' => ['No-shows', 'count'],
            'cancelled' => ['Cancellations', 'count'],
        ],
        'conversations' => [
            'new_conversations' => ['New conversations', 'count'],
            'inbound' => ['Texts received', 'count'],
            'delivered' => ['Texts delivered', 'count'],
            'failed' => ['Texts failed', 'count'],
            'missed_calls' => ['Missed calls', 'count'],
            'median_reply_minutes' => ['Median reply time (minutes)', 'count'],
        ],
        'documents' => [
            'collected' => ['Payments collected, after refunds', 'money'],
            'refunded' => ['Refunded', 'money'],
        ],
        'website' => [
            'pageviews' => ['Page views', 'count'],
            'form_opens' => ['Form opens', 'count'],
            'form_inquiries' => ['Form inquiries', 'count'],
        ],
        'ads' => [
            'google_spend_micros' => ['Google Ads spend (account currency)', 'micros'],
            'meta_spend_micros' => ['Meta Ads spend (account currency)', 'micros'],
        ],
    ];

    /** Metrics and breakdowns that need their own grant inside a section. */
    private const OWNED = [
        'google_spend_micros' => 'ads.google',
        'meta_spend_micros' => 'ads.meta',
        'email_recipients' => 'marketing.email',
        'sms_campaigns' => 'marketing.sms',
    ];

    private function mayRead(string $key, array $sections): bool
    {
        return ! isset(self::OWNED[$key]) || in_array(self::OWNED[$key], $sections, true);
    }

    /**
     * @param  array<int, string>  $sections  what the reader may see
     * @return array<string, mixed>
     */
    public function present(BusinessInsightReport $report, array $sections): array
    {
        $payload = $report->payload;
        $out = [];

        foreach (self::METRICS as $section => $metrics) {
            if (! in_array($section, $sections, true)) {
                continue;
            }

            $current = $payload['current'][$section] ?? [];
            $previous = $payload['previous'][$section] ?? [];

            foreach ($metrics as $key => [$label, $kind]) {
                if (! $this->mayRead($key, $sections)) {
                    continue;
                }

                $out[$section]['metrics'][] = $this->metric($key, $label, $kind, $current[$key] ?? null, $previous[$key] ?? null);
            }
        }

        // Breakdowns are lists, not comparisons.
        foreach (['crm' => ['best_services', 'lost_reasons', 'lead_sources', 'stage_reach', 'closed_sample'], 'marketing' => ['email_recipients', 'sms_campaigns']] as $section => $keys) {
            if (in_array($section, $sections, true)) {
                foreach (array_filter($keys, fn (string $k): bool => $this->mayRead($k, $sections)) as $key) {
                    $out[$section]['breakdowns'][$key] = $payload['current'][$section][$key] ?? [];
                }
            }
        }

        if (isset($payload['seasonal']) && in_array('crm', $sections, true)) {
            $out['crm']['seasonal'] = $payload['seasonal'];
        }

        return [
            'period' => $report->period,
            'date_range' => ['from' => (string) $report->period_start, 'to' => (string) $report->period_end, 'timezone' => $report->timezone],
            'baseline' => 'The ' . ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month'][$report->period] . ' before',
            'generated_at' => $report->generated_at->toIso8601String(),
            'version' => (int) $report->version,
            'revised' => (int) $report->version > 1 ? array_slice((array) $report->revisions, -1)[0] ?? null : null,
            'sections' => $out,
        ];
    }

    /**
     * A custom range: same metric rules, with the previous period and, when
     * available, the same dates a year earlier.
     *
     * @param  array<string, mixed>  $range  from InsightReportService::range()
     * @param  array<int, string>  $sections
     */
    public function presentRange(array $range, array $sections): array
    {
        $payload = $range['payload'];
        $out = [];

        foreach (self::METRICS as $section => $metrics) {
            if (! in_array($section, $sections, true)) {
                continue;
            }

            foreach ($metrics as $key => [$label, $kind]) {
                if (! $this->mayRead($key, $sections)) {
                    continue;
                }

                $value = $payload['current'][$section][$key] ?? null;
                $row = $this->metric($key, $label, $kind, $value, $payload['previous'][$section][$key] ?? null);

                if (isset($payload['year_ago'])) {
                    $row['year_ago'] = $this->metric($key, $label, $kind, $value, $payload['year_ago'][$section][$key] ?? null);
                }

                $out[$section]['metrics'][] = $row;
            }
        }

        return [
            'period' => 'custom',
            'date_range' => ['from' => $range['from'], 'to' => $range['to'], 'timezone' => $range['timezone']],
            'baseline' => 'The ' . $range['days'] . ' days before' . (isset($payload['year_ago']) ? ', and the same dates a year earlier' : ''),
            'year_over_year' => isset($payload['year_ago']),
            'sections' => $out,
        ];
    }

    private function metric(string $key, string $label, string $kind, mixed $current, mixed $previous): array
    {
        $change = null;

        if (is_int($current) && is_int($previous)) {
            $delta = $current - $previous;
            $percent = ($kind === 'count' && $previous >= self::MIN_PERCENT_BASE) ? (int) round($delta * 100 / $previous) : null;
            $change = ['delta' => $delta, 'percent' => $percent];
        }

        return [
            'key' => $key,
            'label' => $label,
            'value' => $current,
            'previous' => $previous,
            'display' => $this->display($kind, $current),
            'previous_display' => $this->display($kind, $previous),
            'change' => $change,
        ];
    }

    private function display(string $kind, mixed $value): string
    {
        if ($value === null) {
            return 'Not enough data';
        }

        return match ($kind) {
            'money' => $value === [] ? '0' : implode(' + ', array_map(fn ($c, $v) => GrowthMoney::format((int) $v, (string) $c), array_keys($value), $value)),
            'percent' => $value . '%',
            'micros' => number_format($value / 1_000_000, 2),
            default => number_format((int) $value),
        };
    }
}
