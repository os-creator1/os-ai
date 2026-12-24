<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Growth\GrowthMoney;
use App\Library\Growth\GrowthViewer;
use App\Library\Insights\Revenue\RevenueOpportunities;
use App\Models\Business;
use App\Models\BusinessInsightPreference;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The daily summary: fixed sentences filled with yesterday's stored figures,
 * today's schedule, money needing attention, what changed since this person's
 * last briefing and at most five next actions. A minor item shown unchanged for
 * several days stops being repeated. Every sentence carries the metric it came
 * from. No model is called and nothing is sent.
 */
class DailyBriefing
{
    private const MAX_ACTIONS = 5;

    /** A minor, unchanged item is shown this many days, then left to the full list. */
    private const MINOR_REPEAT_DAYS = 3;

    public function __construct(
        private readonly InsightReportService $reports,
        private readonly PeriodMetrics $metrics,
        private readonly SectionAccess $access,
        private readonly InsightFeed $feed,
        private readonly RevenueOpportunities $revenue,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(Business $business, User $user, GrowthViewer $viewer, string $workspaceUid, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $lines = [];
        $date = null;
        $sections = [];

        // Figures are Business-wide, so a Location-restricted person gets their actions only.
        if ($viewer->fullAccess) {
            $sections = $this->access->allowed($business, $user);
            $report = $this->reports->ensure($business, InsightReportService::DAILY, $now);
            $date = (string) $report->period_start;
            $lines = $this->lines($report->payload['current'], $this->metrics->current($business, $now), $sections);
        }

        $local = $now->setTimezone(InsightReportService::timezone($business));
        $sections = $viewer->fullAccess ? ($sections ?? []) : [];
        $all = $this->feed->top($business, $viewer, $workspaceUid, 25)['insights'];
        [$changes, $seen] = $this->remember($business, $viewer->userId, $local->toDateString(), $all);

        $actions = array_slice(array_values(array_filter($all, fn (array $i) => ! ($i['severity'] === 'info' && ($seen[$i['type']]['days'] ?? 1) > self::MINOR_REPEAT_DAYS))), 0, self::MAX_ACTIONS);
        $urgent = array_values(array_filter($all, fn (array $i) => $i['urgency'] === 'Today'));
        $money = $viewer->fullAccess && $sections !== [] ? $this->revenue->analyse($business, $sections, $now, 3) : null;
        $name = trim((string) $user->first_name);

        return [
            'greeting' => ($local->hour < 12 ? 'Good morning' : ($local->hour < 18 ? 'Good afternoon' : 'Good evening')) . ($name !== '' ? ', ' . $name : ''),
            'date' => $date,
            'timezone' => InsightReportService::timezone($business),
            'lines' => $lines,
            'today' => $this->today($business, $viewer, $sections, $now),
            'urgent' => array_map(fn (array $i) => ['title' => $i['title'], 'headline' => $i['headline'], 'url' => $i['detail_url']], array_slice($urgent, 0, self::MAX_ACTIONS)),
            'revenue_attention' => $money === null || $money['customers'] === 0 ? null : [
                'customers' => $money['customers'],
                'totals' => $money['totals'],
                'categories' => array_map(fn (array $c) => ['label' => $c['label'], 'count' => $c['count']], array_slice($money['categories'], 0, 4)),
            ],
            'changes' => $changes,
            'actions' => $actions,
        ];
    }

    /** Today's appointments and booked events, within the Locations this person can reach. */
    private function today(Business $business, GrowthViewer $viewer, array $sections, CarbonImmutable $now): array
    {
        $zone = InsightReportService::timezone($business);
        $start = $now->setTimezone($zone)->startOfDay();
        $app = (string) config('app.timezone');
        $out = ['date' => $start->toDateString(), 'appointments' => null, 'events' => null];

        if (! $viewer->fullAccess || in_array('calendar', $sections, true)) {
            $query = DB::table('appointments as a')->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
                ->leftJoin('booking_types as t', 't.id', '=', 'a.booking_type_id')
                ->where('l.business_id', $business->id)->where('a.status', 'scheduled')
                ->where('a.start_at', '>=', $start->setTimezone($app))->where('a.start_at', '<', $start->addDay()->setTimezone($app));

            if (! $viewer->fullAccess) {
                $query->whereIn('a.business_location_id', $viewer->accessibleLocationIds ?: [0]);
            }

            $rows = $query->orderBy('a.start_at')->limit(20)->get(['a.start_at', 'a.title', 't.name as type', 'l.name as location']);
            $out['appointments'] = $rows->map(fn (object $r) => [
                'at' => CarbonImmutable::parse($r->start_at, $app)->setTimezone($zone)->format('g:i A'),
                'what' => (string) ($r->title ?: $r->type ?: 'Appointment'),
                'location' => (string) $r->location,
            ])->all();
        }

        if ($viewer->fullAccess && in_array('crm', $sections, true)) {
            $out['events'] = DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'won')
                ->where('event_date', $start->toDateString())->orderBy('id')->limit(20)->pluck('title')->all();
        }

        return $out;
    }

    /**
     * What appeared or cleared since this person's last briefing on an earlier
     * day, and how many days each open item has been showing unchanged.
     *
     * @return array{0: ?array, 1: array<string, array{count: int, days: int, title: string}>}
     */
    private function remember(Business $business, int $userId, string $date, array $insights): array
    {
        $row = BusinessInsightPreference::query()->firstOrNew(['business_id' => $business->id, 'user_id' => $userId],
            ['muted_categories' => [], 'priority_categories' => []]);
        $memory = (array) ($row->briefing_memory ?? []);
        // Same day: keep comparing with the day before, however often it is opened.
        $baseline = ($memory['date'] ?? null) === $date ? ($memory['baseline'] ?? null) : ($memory['seen'] ?? null);
        $seen = [];

        foreach ($insights as $i) {
            $count = (int) ($i['affected_count'] ?? 0);
            $before = $baseline[$i['type']] ?? null;
            $seen[$i['type']] = [
                'count' => $count,
                'days' => $before !== null && $before['count'] === $count ? $before['days'] + 1 : 1,
                'title' => $i['title'],
            ];
        }

        $row->briefing_memory = ['date' => $date, 'baseline' => $baseline, 'seen' => $seen];
        $row->save();

        if ($baseline === null) {
            return [null, $seen];
        }

        return [[
            'new' => array_values(array_column(array_diff_key($seen, $baseline), 'title')),
            'cleared' => array_values(array_column(array_diff_key($baseline, $seen), 'title')),
            'grew' => array_values(array_column(array_filter($seen, fn (array $s, string $type) => isset($baseline[$type]) && $s['count'] > $baseline[$type]['count'], ARRAY_FILTER_USE_BOTH), 'title')),
        ], $seen];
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
