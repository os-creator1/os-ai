<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Growth\GrowthMoney;
use App\Library\Growth\GrowthViewer;
use App\Models\Business;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The daily summary: fixed sentences filled with yesterday's stored figures,
 * today's live state and the top actions. Every sentence carries the metric
 * it came from. No generated text.
 */
class DailyBriefing
{
    public function __construct(
        private readonly InsightReportService $reports,
        private readonly PeriodMetrics $metrics,
        private readonly SectionAccess $access,
        private readonly InsightFeed $feed,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(Business $business, User $user, GrowthViewer $viewer, string $workspaceUid, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $lines = [];
        $date = null;

        // Figures are Business-wide, so a Location-restricted person gets their actions only.
        if ($viewer->fullAccess) {
            $sections = $this->access->allowed($business, $user);
            $report = $this->reports->ensure($business, InsightReportService::DAILY, $now);
            $date = (string) $report->period_start;
            $lines = $this->lines($report->payload['current'], $this->metrics->current($business, $now), $sections);
        }

        $local = $now->setTimezone(InsightReportService::timezone($business));
        $name = trim((string) $user->first_name);

        return [
            'greeting' => ($local->hour < 12 ? 'Good morning' : ($local->hour < 18 ? 'Good afternoon' : 'Good evening')) . ($name !== '' ? ', ' . $name : ''),
            'date' => $date,
            'timezone' => InsightReportService::timezone($business),
            'lines' => $lines,
            'actions' => $this->feed->top($business, $viewer, $workspaceUid, 3)['insights'],
        ];
    }

    /** @return array<int, array{text: string, source: string, values: array<string, mixed>}> */
    private function lines(array $day, array $now, array $sections): array
    {
        $lines = [];
        $add = function (string $text, string $source, array $values) use (&$lines): void {
            $lines[] = compact('text', 'source', 'values');
        };
        $can = fn (string $s) => in_array($s, $sections, true);
        $money = fn (array $totals) => implode(' and ', array_map(fn ($c, $v) => GrowthMoney::format($v, $c), array_keys($totals), $totals));

        if ($can('crm')) {
            $leads = (int) ($day['crm']['new_leads'] ?? 0);
            $text = 'Yesterday you received ' . GrowthMoney::plural($leads, 'new lead');
            $values = ['new_leads' => $leads];

            if ($can('calendar')) {
                $booked = (int) ($day['calendar']['booked'] ?? 0);
                $text .= ' and booked ' . GrowthMoney::plural($booked, 'appointment');
                $values['booked'] = $booked;
            }

            $add($text . '.', 'daily_report', $values);

            if (($waiting = (int) $now['crm']['awaiting_first_reply']) > 0) {
                $add(GrowthMoney::plural($waiting, 'lead is', 'leads are') . ' still waiting for a first reply.', 'live', ['awaiting_first_reply' => $waiting]);
            }
        } elseif ($can('calendar')) {
            $booked = (int) ($day['calendar']['booked'] ?? 0);
            $add('Yesterday you booked ' . GrowthMoney::plural($booked, 'appointment') . '.', 'daily_report', ['booked' => $booked]);
        }

        if ($can('conversations') && ($missed = (int) ($day['conversations']['missed_calls'] ?? 0)) > 0) {
            $add(GrowthMoney::plural($missed, 'call was', 'calls were') . ' missed yesterday.', 'daily_report', ['missed_calls' => $missed]);
        }

        if ($can('documents')) {
            if (($collected = $day['documents']['collected'] ?? []) !== []) {
                $add('You collected ' . $money($collected) . ' yesterday.', 'daily_report', ['collected' => $collected]);
            }

            if ($now['documents']['overdue_deposits'] !== []) {
                $add('You have ' . $money($now['documents']['overdue_deposits']) . ' in overdue deposits.', 'live', ['overdue_deposits' => $now['documents']['overdue_deposits']]);
            }

            // Said only when it adds something to the deposit line.
            if ($now['documents']['overdue'] !== [] && $now['documents']['overdue'] !== $now['documents']['overdue_deposits']) {
                $add('Total overdue, including deposits: ' . $money($now['documents']['overdue']) . '.', 'live', ['overdue' => $now['documents']['overdue']]);
            }
        }

        return $lines;
    }
}
