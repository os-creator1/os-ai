<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Growth\GrowthAffectedRecords;
use App\Library\Growth\GrowthOpportunityPresenter;
use App\Library\Growth\GrowthOpportunityReader;
use App\Library\Growth\GrowthRuleRegistry;
use App\Library\Growth\GrowthViewer;
use App\Models\Business;
use App\Models\User;
use App\Models\BusinessInsightPreference;
use App\Models\Opportunity;
use Carbon\CarbonImmutable;

/**
 * The ranked insight list other surfaces consume (AI Home, the owner app, the
 * assistant). It reads stored Opportunities only — through the same scoped
 * reader as the Growth Center — and adds no second store, engine or action
 * path.
 *
 * RANKING = the engine's priority score (impact, urgency, goals, confidence,
 * freshness, effort), + 5 when the finding expires soon (urgency 5), + 10 for
 * a category the person asked to see first. Muted categories are left out.
 * One row per kind of problem: several Locations collapse into one.
 */
class InsightFeed
{
    private const SCAN_CAP = 300;

    public function __construct(
        private readonly GrowthOpportunityReader $reader,
        private readonly GrowthOpportunityPresenter $presenter,
        private readonly GrowthAffectedRecords $affected,
        private readonly InsightActions $actions,
        private readonly Actions\RecommendationActions $plans,
        private readonly FindingAccess $access,
    ) {
    }

    /** @return array{insights: array<int, array<string, mixed>>, total: int} */
    public function top(Business $business, GrowthViewer $viewer, string $workspaceUid, int $limit = 5): array
    {
        [$muted, $first] = $this->preferences($business, $viewer->userId);

        $rows = $this->reader->applyState($this->access->query($business, $viewer), GrowthOpportunityReader::STATE_OPEN)
            ->orderByDesc('priority_score')->orderByDesc('impact')->orderBy('first_detected_at')->orderBy('id')
            ->limit(self::SCAN_CAP)
            ->get();

        $groups = $rows
            ->reject(fn (Opportunity $o) => in_array($this->category($o), $muted, true))
            ->groupBy('type')
            ->map(function ($group) use ($first) {
                $lead = $group->first();

                return [
                    'row' => $lead,
                    'also' => $group->count() - 1,
                    'rank' => (int) $lead->priority_score
                        + ((int) $lead->urgency >= 5 ? 5 : 0)
                        + (in_array($this->category($lead), $first, true) ? 10 : 0),
                ];
            })
            ->sortByDesc('rank')
            ->values();

        $names = GrowthOpportunityPresenter::locationNames($business->id);

        return [
            'total' => $groups->count(),
            'insights' => $groups->take(max(1, min(50, $limit)))
                ->map(fn (array $g) => $this->withProposal($this->insight($g['row'], $names, $workspaceUid, $business->uid), $g['row'], $business, $viewer, $workspaceUid)
                    + ['more_locations' => $g['also'], 'rank' => $g['rank']])
                ->all(),
        ];
    }

    /** The stored finding, only when this person may read it (and, if asked, only while it is open). */
    public function row(Business $business, GrowthViewer $viewer, string $uid, bool $openOnly = false): ?Opportunity
    {
        $query = $this->access->query($business, $viewer);

        if ($openOnly) {
            $query = $this->reader->applyState($query, GrowthOpportunityReader::STATE_OPEN);
        }

        return $query->where('uid', $uid)->first();
    }

    /** One insight with its affected records, or null when this viewer may not see it. */
    public function find(Business $business, GrowthViewer $viewer, string $workspaceUid, string $uid): ?array
    {
        $row = $this->row($business, $viewer, $uid);

        if ($row === null) {
            return null;
        }

        $insight = $this->withProposal($this->insight($row, GrowthOpportunityPresenter::locationNames($business->id), $workspaceUid, $business->uid), $row, $business, $viewer, $workspaceUid);
        $domain = GrowthRuleRegistry::find($row->type)?->definition()->domain ?? '';
        $uids = $row->evidence[0]['observed_value']['uids'] ?? [];

        $insight['affected_records'] = $this->affected->resolve($domain, is_array($uids) ? $uids : [], (int) $business->id, $viewer, $workspaceUid, $business->uid);

        return $insight;
    }

    /** What can be prepared for an open finding, record by record; null when it is closed or hidden from this viewer. */
    public function actionPlan(Business $business, GrowthViewer $viewer, string $workspaceUid, string $uid): ?array
    {
        $row = $this->row($business, $viewer, $uid, openOnly: true);
        $user = $row === null ? null : User::query()->find($viewer->userId);

        if ($row === null || $user === null) {
            return null;
        }

        $evidence = $row->evidence[0]['observed_value'] ?? [];
        $insight = $this->insight($row, GrowthOpportunityPresenter::locationNames($business->id), $workspaceUid, $business->uid);
        $evidence = is_array($evidence) ? $evidence : [];
        $plan = $this->plans->supports($row->type)
            ? $this->plans->plan($business, $user, $workspaceUid, $row->type, $evidence)
            : ['items' => [], 'notes' => [], 'selectable' => false];

        return [
            'insight_id' => $row->uid,
            'type' => $row->type,
            'title' => $insight['title'],
            'headline' => $insight['headline'],
            'evidence' => $insight['evidence'],
            'fallback' => ['label' => $insight['action']['label'], 'url' => $insight['action']['url']],
        ] + $plan;
    }

    /** A structured action the AI engine can prepare for this finding, or null. */
    private function withProposal(array $insight, Opportunity $o, Business $business, GrowthViewer $viewer, string $workspaceUid): array
    {
        $evidence = $o->evidence[0]['observed_value'] ?? [];
        $proposal = $this->actions->for($business, $viewer->userId, $o->type, is_array($evidence) ? $evidence : []);
        $insight['action']['proposal'] = $proposal !== null && $this->actions->offers($business, $viewer->userId, $workspaceUid, $proposal['tool']) ? $proposal : null;

        // Where the record-by-record actions for this finding are, if it has any.
        $insight['action']['plan_url'] = $this->plans->supports($o->type)
            ? route('customer.workspaces.businesses.insights.actions', [$workspaceUid, $business->uid, $o->uid], false)
            : null;

        if ($proposal !== null && $insight['action']['proposal'] === null) {
            $insight['action']['disabled_reason'] = $this->actions->status($business, $viewer->userId, $workspaceUid, $proposal['tool'])['reason'];
        }

        // Lists of people need choosing first, so the single button gives way to the plan.
        if ($insight['action']['proposal'] !== null && $insight['action']['proposal']['tool'] === 'draft_reply') {
            $insight['action']['single_proposal'] = $insight['action']['proposal'];
        }

        return $insight;
    }

    /** @return array{0: array<int, string>, 1: array<int, string>} muted, prioritised categories */
    public function preferences(Business $business, int $userId): array
    {
        $row = BusinessInsightPreference::query()->where('business_id', $business->id)->where('user_id', $userId)->first();

        return [$row?->muted_categories ?? [], $row?->priority_categories ?? []];
    }

    private function category(Opportunity $o): string
    {
        return GrowthRuleRegistry::find($o->type)?->definition()->category->value ?? '';
    }

    /** @return array<string, mixed> */
    private function insight(Opportunity $o, array $names, string $workspaceUid, string $businessUid): array
    {
        $card = $this->presenter->present($o, $names, $workspaceUid, $businessUid);
        $definition = GrowthRuleRegistry::find($o->type)?->definition();
        $evidence = $o->evidence[0]['observed_value'] ?? [];
        $evidence = is_array($evidence) ? $evidence : [];
        $urgency = (int) $o->urgency;

        return [
            'id' => $o->uid,
            'type' => $o->type,
            'category' => $card['category'],
            'category_label' => $card['category_label'],
            'title' => $card['title'],
            'headline' => $card['headline'],
            'explanation' => trim($card['summary'] . ' ' . ($card['why'] ?? '')),
            'evidence' => ['summary' => $card['evidence_summary'], 'figures' => array_diff_key($evidence, ['uids' => true])],
            'date_range' => $this->dateRange($o, $evidence),
            'baseline' => $this->baseline($evidence),
            'impact' => $this->impact($card, $evidence),
            'confidence' => $card['confidence'],
            'urgency' => $urgency >= 5 ? 'Today' : ($urgency >= 3 ? 'This week' : 'When you can'),
            'severity' => (int) $o->impact >= 5 && $urgency >= 4 ? 'critical' : ((int) $o->impact >= 4 ? 'warning' : 'info'),
            'location' => $card['location_name'],
            'affected_count' => isset($evidence['count']) ? (int) $evidence['count'] : null,
            'action' => [
                'label' => $card['action_label'],
                'url' => $card['action_url'],
                'registry_key' => $definition?->actionKey,
            ],
            'detail_url' => $card['detail_url'],
            'controls' => ['dismiss' => true, 'snooze' => true, 'resolve' => true],
        ];
    }

    private function dateRange(Opportunity $o, array $evidence): array
    {
        $asOf = isset($o->evidence[0]['retrieved_at'])
            ? CarbonImmutable::parse($o->evidence[0]['retrieved_at'])
            : CarbonImmutable::parse($o->last_confirmed_at ?? $o->updated_at);

        $days = isset($evidence['window_days']) ? (int) $evidence['window_days'] : null;

        return [
            'from' => $days === null ? null : $asOf->subDays($days)->toDateString(),
            'to' => $asOf->toDateString(),
            'label' => $days === null ? 'As of ' . $asOf->format('M j, Y') : 'Last ' . $days . ' days',
        ];
    }

    private function baseline(array $evidence): ?array
    {
        foreach ([
            'previous_percent' => ['Previous period', '%'],
            'previous_median_minutes' => ['Previous 30 days', ' minutes'],
            'previous' => ['Previous period', ''],
            'threshold_percent' => ['Alert threshold', '%'],
            'threshold_minutes' => ['Response target', ' minutes'],
            'threshold_hours' => ['Response window', ' hours'],
            'threshold_days' => ['Alert threshold', ' days'],
        ] as $key => [$label, $unit]) {
            if (isset($evidence[$key]) && is_numeric($evidence[$key])) {
                return ['label' => $label, 'value' => (int) $evidence[$key] . $unit];
            }
        }

        return null;
    }

    private function impact(array $card, array $evidence): array
    {
        $value = $card['evidence']['value'] ?? null;

        return [
            'level' => $card['impact'],
            'amount' => $value,
            'assumption' => $value === null
                ? 'No money estimate: there is not enough recorded data to put a figure on this.'
                : 'The sum of amounts recorded on the affected deals or payments. Open deals are potential value, not guaranteed revenue.',
            'expected' => $card['expected'],
        ];
    }
}
