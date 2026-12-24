<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Enums\Opportunity\OpportunityFreshness;
use App\Enums\Opportunity\OpportunityStatus;
use App\Library\Dashboard\AgencyClientPortfolio;
use App\Library\Growth\GrowthOpportunityEligibility;
use App\Library\Growth\GrowthRuleRegistry;
use App\Models\Business;
use App\Models\BusinessInsightReport;
use App\Models\Opportunity;

/**
 * One Agency's linked clients, ordered by who needs attention. The caller must
 * already have proven Agency authority over $agencyWorkspaceId; the client set
 * comes only from that Workspace's ACTIVE relationships. It returns counts and
 * fixed rule titles — no client contact, message or money data.
 */
class AgencyOverview
{
    public function __construct(
        private readonly AgencyClientPortfolio $portfolio,
        private readonly GrowthOpportunityEligibility $eligibility,
    ) {
    }

    /** @return array{clients: array<int, array<string, mixed>>, total: int, truncated: bool} */
    public function forAgency(int $agencyWorkspaceId): array
    {
        $all = $this->portfolio->activeClientsFor($agencyWorkspaceId);
        $cap = max(1, (int) config('business_insights.agency.client_cap', 100));
        $clients = array_slice($all, 0, $cap);
        $ids = array_map(fn ($c) => $c->id, $clients);

        $open = Opportunity::query()
            ->whereIn('business_id', $ids)
            ->whereIn('worker_key', GrowthRuleRegistry::workerKeys())
            ->where('freshness', OpportunityFreshness::Current->value)
            ->whereIn('status', [OpportunityStatus::Open->value, OpportunityStatus::AwaitingApproval->value])
            ->orderByDesc('priority_score')
            ->orderBy('id')
            ->limit(5000)
            ->get(['business_id', 'type', 'impact', 'priority_score'])
            ->groupBy('business_id');

        $reports = BusinessInsightReport::query()
            ->whereIn('business_id', $ids)
            ->where('period', InsightReportService::WEEKLY)
            ->where('period_start', '>=', now()->subDays(21)->toDateString())
            ->orderByDesc('period_start')
            ->get()
            ->unique('business_id')
            ->keyBy('business_id');

        $models = Business::query()->with('workspace')->whereIn('id', $ids)->get()->keyBy('id');
        $rows = [];

        foreach ($clients as $client) {
            $business = $models->get($client->id);
            $blocked = $business === null ? [] : $this->eligibility->ineligibleTypes($business);
            $items = ($open->get($client->id) ?? collect())
                ->filter(fn ($o) => GrowthRuleRegistry::find($o->type) !== null && ! in_array($o->type, $blocked, true));
            $high = $items->where('impact', '>=', 4)->count();
            $report = $reports->get($client->id);

            $rows[] = [
                'name' => $client->name,
                'workspace_uid' => $client->workspaceUid,
                'open' => $items->count(),
                'high_impact' => $high,
                'attention' => $high * 10 + $items->count(),
                'top' => $items->unique('type')->take(3)->map(fn ($o) => GrowthRuleRegistry::find($o->type)->definition()->title)->values()->all(),
                'week' => $report === null ? null : [
                    'from' => (string) $report->period_start,
                    'new_leads' => $report->payload['current']['crm']['new_leads'] ?? null,
                    'previous_new_leads' => $report->payload['previous']['crm']['new_leads'] ?? null,
                    'booked' => $report->payload['current']['calendar']['booked'] ?? null,
                ],
            ];
        }

        usort($rows, fn (array $a, array $b) => [$b['attention'], $a['name']] <=> [$a['attention'], $b['name']]);

        return ['clients' => $rows, 'total' => count($all), 'truncated' => count($all) > $cap];
    }
}
