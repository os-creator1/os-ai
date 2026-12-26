<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Enums\Opportunity\OpportunityFreshness;
use App\Enums\Opportunity\OpportunityStatus;
use App\Library\Dashboard\AgencyClientPortfolio;
use App\Library\Growth\GrowthOpportunityEligibility;
use App\Library\Growth\GrowthRuleRegistry;
use App\Models\Business;
use App\Models\Opportunity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The health of one Agency's linked clients. The caller must already have
 * proven Agency authority over $agencyWorkspaceId; the client set comes only
 * from that Workspace's ACTIVE relationships. It returns counts and fixed
 * sentences — never a client's contact, message or money data.
 *
 * Every measure is one grouped query over all the clients (chunked), so cost
 * grows with rows, not with one query per client. The list is paged.
 *
 * The assessment describes what is recorded now. It does NOT predict whether a
 * client will cancel: no validated model for that exists.
 */
class AgencyOverview
{
    public const PAGE_SIZE = 25;

    /** concern key => label shown as a filter */
    public const CONCERNS = [
        'immediate' => 'Needs attention now',
        'declining_leads' => 'Fewer leads',
        'declining_bookings' => 'Fewer bookings',
        'integrations' => 'Failed connections',
        'response' => 'Slow or missing replies',
        'website' => 'Website problems',
        'seo' => 'SEO changes',
        'advertising' => 'Advertising concerns',
        'onboarding' => 'Setup incomplete',
        'inactive' => 'Inactive',
        'authorization' => 'Google not connected',
        'approvals' => 'Approvals waiting',
    ];

    private const RESPONSE_TYPES = ['responses.slow_first_response:v1', 'responses.missed_calls:v1', 'conversations.inbound_awaiting_reply:v1', 'crm.unanswered_new_leads:v1'];

    private const DECLINE_MIN = 5;

    private const CHUNK = 500;

    public function __construct(
        private readonly AgencyClientPortfolio $portfolio,
        private readonly GrowthOpportunityEligibility $eligibility,
    ) {
    }

    /**
     * @return array{clients: array<int, array<string, mixed>>, total: int, matching: int, page: int, pages: int, summary: array<string, int>}
     */
    public function forAgency(int $agencyWorkspaceId, ?string $concern = null, string $search = '', int $page = 1, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $clients = $this->portfolio->activeClientsFor($agencyWorkspaceId);
        $ids = array_values(array_map(fn ($c) => $c->id, $clients));
        $data = $this->measure($ids, $agencyWorkspaceId, $now);
        $data['findings'] = $this->eligible($data['findings']);

        $rows = array_map(fn ($c) => $this->assess($c, $data), $clients);
        $summary = array_fill_keys(array_keys(self::CONCERNS), 0);

        foreach ($rows as $row) {
            foreach (array_keys($row['concerns']) as $key) {
                $summary[$key]++;
            }
        }

        $matching = array_values(array_filter($rows, fn (array $r) => ($concern === null || ! isset(self::CONCERNS[$concern]) || isset($r['concerns'][$concern]))
            && ($search === '' || mb_stripos($r['name'], $search) !== false)));
        usort($matching, fn (array $a, array $b) => [$b['attention'], $a['name']] <=> [$a['attention'], $b['name']]);

        $pages = max(1, (int) ceil(count($matching) / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $visible = array_slice($matching, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

        return [
            'clients' => $this->withTitles($visible, $data['findings']),
            'total' => count($rows),
            'matching' => count($matching),
            'page' => $page,
            'pages' => $pages,
            'summary' => $summary,
        ];
    }

    /** @return array<string, Collection> every measure keyed by business id */
    private function measure(array $ids, int $agencyWorkspaceId, CarbonImmutable $now): array
    {
        $recent = $now->subDays(30);
        $before = $now->subDays(60);

        $grouped = function (\Closure $query) use ($ids): Collection {
            $out = collect();

            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $out = $out->concat($query($chunk)->get());
            }

            return $out;
        };
        $window = fn (string $column) => "SUM(CASE WHEN {$column} >= ? THEN 1 ELSE 0 END) AS current_count, SUM(CASE WHEN {$column} < ? THEN 1 ELSE 0 END) AS previous_count";

        return [
            'findings' => $grouped(fn (array $chunk) => Opportunity::query()
                ->whereIn('business_id', $chunk)
                ->whereIn('worker_key', GrowthRuleRegistry::workerKeys())
                ->where('freshness', OpportunityFreshness::Current->value)
                ->whereIn('status', [OpportunityStatus::Open->value, OpportunityStatus::AwaitingApproval->value])
                ->select(['business_id', 'type', 'impact', 'urgency', 'status']))
                ->filter(fn ($o) => GrowthRuleRegistry::find($o->type) !== null)->groupBy('business_id'),
            'leads' => $grouped(fn (array $chunk) => DB::table('crm_opportunities')->whereIn('business_id', $chunk)->where('created_at', '>=', $before)
                ->groupBy('business_id')->selectRaw('business_id, ' . $window('created_at'), [$recent, $recent]))->keyBy('business_id'),
            'bookings' => $grouped(fn (array $chunk) => DB::table('appointments as a')->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
                ->whereIn('l.business_id', $chunk)->where('a.created_at', '>=', $before)->where('a.status', '!=', 'cancelled')
                ->groupBy('l.business_id')->selectRaw('l.business_id AS business_id, ' . $window('a.created_at'), [$recent, $recent]))->keyBy('business_id'),
            'messages' => $grouped(fn (array $chunk) => DB::table('reports')->whereIn('business_id', $chunk)->where('created_at', '>=', $recent)
                ->groupBy('business_id')->selectRaw('business_id, COUNT(*) AS c'))->keyBy('business_id'),
            'businesses' => $grouped(fn (array $chunk) => DB::table('businesses')->whereIn('id', $chunk)->select(['id', 'created_at', 'status']))->keyBy('id'),
            'onboarding' => $grouped(fn (array $chunk) => DB::table('customer_onboardings')->whereIn('business_id', $chunk)->where('is_required', true)
                ->whereNotIn('status', ['completed', 'dismissed'])->select(['business_id']))->keyBy('business_id'),
            'google' => $grouped(fn (array $chunk) => DB::table('business_google_connections')->whereIn('business_id', $chunk)
                ->where('product', \App\Enums\GoogleBusinessProfile\GoogleConnectionProduct::BusinessProfile->value)->where('state', 'active')->select(['business_id']))->keyBy('business_id'),
            'tasks' => $grouped(fn (array $chunk) => DB::table('agency_seo_tasks')->where('agency_workspace_id', $agencyWorkspaceId)->whereIn('business_id', $chunk)
                ->where('status', 'awaiting_approval')->groupBy('business_id')->selectRaw('business_id, COUNT(*) AS c'))->keyBy('business_id'),
            'posts' => $grouped(fn (array $chunk) => DB::table('gbp_publish_items')->whereIn('business_id', $chunk)->where('status', 'draft')
                ->groupBy('business_id')->selectRaw('business_id, COUNT(*) AS c'))->keyBy('business_id'),
            'seo' => $grouped(fn (array $chunk) => DB::table('agency_seo_snapshots')->where('agency_workspace_id', $agencyWorkspaceId)->whereIn('business_id', $chunk)
                ->where('captured_on', '>=', $now->subDays(62)->toDateString())->orderBy('captured_on')
                ->select(['business_id', 'captured_on', 'health_score', 'avg_map_position']))->groupBy('business_id'),
        ];
    }

    private function assess(object $client, array $data): array
    {
        $id = $client->id;
        $findings = $data['findings']->get($id) ?? collect();
        $types = $findings->pluck('type');
        $concerns = [];

        $trend = function (string $key, string $concern, string $noun) use ($data, $id, &$concerns): array {
            $row = $data[$key]->get($id);
            $current = (int) ($row->current_count ?? 0);
            $previous = (int) ($row->previous_count ?? 0);

            if ($previous >= self::DECLINE_MIN && $current * 10 <= $previous * 7) {
                $concerns[$concern] = ucfirst($noun) . " fell from {$previous} to {$current} (last 30 days against the 30 before).";
            }

            return ['current' => $current, 'previous' => $previous];
        };

        $leads = $trend('leads', 'declining_leads', 'leads');
        $bookings = $trend('bookings', 'declining_bookings', 'bookings');

        $count = fn (\Closure $match) => $types->filter($match)->unique()->count();

        if (($n = $count(fn (string $t) => str_starts_with($t, 'integrations.'))) > 0) {
            $concerns['integrations'] = 'A connected service stopped working.';
        }
        if ($count(fn (string $t) => in_array($t, self::RESPONSE_TYPES, true)) > 0) {
            $concerns['response'] = 'Customers are waiting too long, or calls were not followed up.';
        }
        if (($n = $count(fn (string $t) => str_starts_with($t, 'website.'))) > 0) {
            $concerns['website'] = $n . ' website ' . ($n === 1 ? 'problem is' : 'problems are') . ' open.';
        }
        if ($count(fn (string $t) => str_starts_with($t, 'ads.') && $t !== 'ads.connection_needed:v1') > 0) {
            $concerns['advertising'] = 'Advertising needs a look.';
        }

        if (($seo = $this->seoChange($data['seo']->get($id))) !== null) {
            $concerns['seo'] = $seo;
        } elseif ($types->contains('competitors.advancing:v1')) {
            $concerns['seo'] = 'A competitor is showing up more often in map results.';
        }

        if ($data['onboarding']->has($id)) {
            $concerns['onboarding'] = 'Required setup is not finished.';
        }

        $business = $data['businesses']->get($id);
        $old = $business !== null && $business->created_at !== null && CarbonImmutable::parse($business->created_at)->lte(CarbonImmutable::now()->subDays(30));

        if ($old && $leads['current'] === 0 && $bookings['current'] === 0 && (int) ($data['messages']->get($id)->c ?? 0) === 0) {
            $concerns['inactive'] = 'No new lead, appointment or message in 30 days.';
        }

        if (! $data['google']->has($id)) {
            $concerns['authorization'] = 'Google is not connected, so Google results cannot be checked.';
        }

        $approvals = (int) ($data['tasks']->get($id)->c ?? 0) + (int) ($data['posts']->get($id)->c ?? 0)
            + $findings->where('status', OpportunityStatus::AwaitingApproval)->count();

        if ($approvals > 0) {
            $concerns['approvals'] = $approvals . ($approvals === 1 ? ' item is' : ' items are') . ' waiting for approval.';
        }

        $high = $findings->where('impact', '>=', 4)->count();
        $urgent = $findings->filter(fn ($o) => (int) $o->impact >= 4 && (int) $o->urgency >= 5)->count();

        if ($urgent > 0 || isset($concerns['integrations'])) {
            $concerns = ['immediate' => $urgent > 0 ? $urgent . ' urgent, high-impact ' . ($urgent === 1 ? 'finding.' : 'findings.') : 'A failed connection is stopping work.'] + $concerns;
        }

        $watch = array_diff_key($concerns, ['authorization' => 1, 'approvals' => 1]);
        $status = isset($concerns['immediate']) ? 'Needs attention now' : ($watch !== [] || $high > 0 ? 'Worth a look'
            : ($leads['current'] + $leads['previous'] + $findings->count() === 0 ? 'Not enough activity to judge' : 'No concerns found'));

        return [
            'business_id' => $id,
            'name' => $client->name,
            'workspace_uid' => $client->workspaceUid,
            'status' => $status,
            'concerns' => $concerns,
            'leads' => $leads,
            'bookings' => $bookings,
            'open' => $findings->count(),
            'high_impact' => $high,
            'attention' => $urgent * 100 + (isset($concerns['integrations']) ? 50 : 0) + $high * 10 + count($watch) * 5 + $findings->count(),
        ];
    }

    private function seoChange(?Collection $snapshots): ?string
    {
        if ($snapshots === null || $snapshots->count() < 2) {
            return null;
        }

        $latest = $snapshots->last();
        $cutoff = CarbonImmutable::parse($latest->captured_on)->subDays(21)->toDateString();
        $earlier = $snapshots->filter(fn ($s) => substr((string) $s->captured_on, 0, 10) <= $cutoff)->last();

        if ($earlier === null) {
            return null;
        }

        if ($earlier->health_score !== null && $latest->health_score !== null && $earlier->health_score - $latest->health_score >= 10) {
            return "SEO health score fell from {$earlier->health_score} to {$latest->health_score}.";
        }

        if ($earlier->avg_map_position !== null && $latest->avg_map_position !== null && $latest->avg_map_position - $earlier->avg_map_position >= 2) {
            return 'Average map position slipped from ' . round((float) $earlier->avg_map_position, 1) . ' to ' . round((float) $latest->avg_map_position, 1) . '.';
        }

        return null;
    }

    /**
     * Drops findings from modules a client no longer has, BEFORE anything is
     * counted, so status, filters and ranking agree with the client's own list.
     * Only clients that have findings are checked.
     */
    private function eligible(Collection $findings): Collection
    {
        if ($findings->isEmpty()) {
            return $findings;
        }

        $models = Business::query()->with('workspace')->whereIn('id', $findings->keys()->all())->get()->keyBy('id');

        return $findings->map(function (Collection $rows, int|string $id) use ($models): Collection {
            $business = $models->get($id);
            $blocked = $business === null ? [] : $this->eligibility->ineligibleTypes($business);

            return $rows->reject(fn ($o) => in_array($o->type, $blocked, true))->values();
        });
    }

    /** Rule titles for the visible page only. */
    private function withTitles(array $rows, Collection $findings): array
    {
        return array_map(function (array $row) use ($findings) {
            $row['top'] = ($findings->get($row['business_id']) ?? collect())
                ->sortByDesc(fn ($o) => [(int) $o->impact, (int) $o->urgency])
                ->unique('type')->take(3)
                ->map(fn ($o) => GrowthRuleRegistry::find($o->type)->definition()->title)->values()->all();
            unset($row['business_id'], $row['attention']);

            return $row;
        }, $rows);
    }
}
