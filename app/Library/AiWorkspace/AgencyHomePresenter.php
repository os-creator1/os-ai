<?php

namespace App\Library\AiWorkspace;

use App\Library\AgencySeo\AgencyBudget;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\TaskStatus;
use App\Library\Dashboard\AgencyClientPortfolio;
use App\Library\Dashboard\DashboardSnapshot;
use App\Library\Dashboard\DashboardStatusReader;
use App\Library\Navigation\BusinessCandidate;
use App\Library\Navigation\CustomerContext;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoTask;
use App\Models\GbpPublishItem;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * AI Home for an Agency account. The clients are exactly those of the Agency Account Home (active
 * relationships of this Agency, nothing else), and every column is a stored fact read in one grouped
 * query. Nothing here changes a client: opening one is Agency "view as", and approvals and bulk work
 * happen on the agency's own screens, which preview them. No model is called.
 */
final class AgencyHomePresenter
{
    public function __construct(
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly AgencyClientPortfolio $portfolio,
        private readonly DashboardStatusReader $statuses,
        private readonly SidebarNavigation $sidebar,
    ) {
    }

    /** @return array<string, mixed>|null null = show Classic Home */
    public function present(?DashboardSnapshot $dashboard, CustomerContext $context, User $user): ?array
    {
        $agency = $this->agency($dashboard, $context, $user);

        if ($agency === null) {
            return null;
        }

        $clients = $this->portfolio->activeClientsFor((int) $agency->id);
        $ids = array_map(fn (BusinessCandidate $c): int => $c->id, $clients);
        $unavailable = [];
        $read = function (string $what, callable $query) use (&$unavailable) {
            try {
                return $query();
            } catch (Throwable $e) {
                report($e);
                $unavailable[] = $what;

                return null;
            }
        };

        $flags = $read('status', fn () => $this->statuses->forBusinesses($ids)) ?? [];
        $approvals = $read('approvals', fn () => $this->pendingApprovals((int) $agency->id, $ids));
        $published = $read('websites', fn () => $ids === [] ? [] : DB::table('websites')->whereIn('business_id', $ids)->whereNotNull('published_revision_id')->pluck('business_id')->flip()->all());
        $insights = $read('leads', fn () => $this->insights((int) $agency->id));
        $setup = $read('setup', fn () => $this->openSetups($ids)) ?? [];

        $rows = [];

        foreach ($clients as $client) {
            $insight = $insights[$client->workspaceUid] ?? null;
            $week = $insight['week'] ?? null;
            $declining = $week !== null && $week['new_leads'] !== null && $week['previous_new_leads'] !== null && $week['new_leads'] < $week['previous_new_leads'];
            $attention = [];

            foreach (isset($flags[$client->id]) ? $flags[$client->id]->attentionTypes() : [] as $type) {
                $attention[] = $type->sentence();
            }

            $attention = array_merge($attention, $insight['top'] ?? []);

            $rows[] = [
                'uid' => $client->uid,
                'name' => $client->name,
                'openUrl' => $client->isSelectable() && Route::has('customer.workspaces.clients.view-as')
                    ? route('customer.workspaces.clients.view-as', [$agency->uid, $client->workspaceUid], false)
                    : null,
                'active' => $client->isSelectable(),
                'attention' => $attention,
                'approvals' => $approvals === null ? null : ($approvals[$client->id] ?? 0),
                'website' => $published === null ? null : isset($published[$client->id]),
                'incomplete' => ! $client->isSelectable() || isset($setup[$client->id]),
                'leads' => $week === null || $week['new_leads'] === null ? null : ['now' => $week['new_leads'], 'before' => $week['previous_new_leads']],
                'declining' => $declining,
            ];
        }

        usort($rows, fn (array $a, array $b): int => [count($b['attention']) + ($b['approvals'] ?? 0), $a['name']] <=> [count($a['attention']) + ($a['approvals'] ?? 0), $b['name']]);

        return [
            'nav' => $this->sidebar->for($context, $user),
            'business' => ['name' => (string) $agency->name, 'place' => 'Agency account', 'initials' => SidebarNavigation::initials((string) $agency->name)],
            'grove' => $this->grove($agency),
            'heading' => $agency->name,
            'userName' => trim((string) $user->first_name),
            'rows' => $rows,
            'unavailable' => $unavailable,
            'leadsAvailable' => $insights !== null && $insights !== [],
            'counts' => [
                'clients' => count($rows),
                'attention' => count(array_filter($rows, fn (array $r): bool => $r['attention'] !== [])),
                'declining' => count(array_filter($rows, fn (array $r): bool => $r['declining'])),
                'incomplete' => count(array_filter($rows, fn (array $r): bool => $r['incomplete'])),
                'approvals' => array_sum(array_column($rows, 'approvals')),
                'website' => count(array_filter($rows, fn (array $r): bool => $r['website'] === false)),
            ],
            'spending' => $this->spending($agency, $user),
            'links' => $this->links($agency),
            'capacity' => $dashboard->band(DashboardSnapshot::BAND_CAPACITY),
            'account' => $dashboard->band(DashboardSnapshot::BAND_ACCOUNT),
        ];
    }

    /** Session 1's agency API, when it is installed and switched on. Every call is authorized there again. */
    private function grove(Workspace $agency): ?string
    {
        $route = 'customer.workspaces.agency.grove.operations';

        return Route::has($route) && config('grove.api_enabled')
            ? preg_replace('#/operations$#', '', route($route, [$agency->uid], false))
            : null;
    }

    /** The same authority and eligibility the agency's own screens require. */
    private function agency(?DashboardSnapshot $dashboard, CustomerContext $context, User $user): ?Workspace
    {
        $frame = $context->frameWorkspace();

        if ($dashboard === null || $dashboard->kind !== DashboardSnapshot::KIND_AGENCY || $frame === null || $context->isViewingAsClient()) {
            return null;
        }

        $agency = Workspace::query()->find($frame->id);

        if ($agency === null || ! $this->relationships->actorHasAgencyAuthority((int) $user->id, $agency)) {
            return null;
        }

        try {
            $this->relationships->assertAgencyWorkspaceHasManagementEligibility($agency);
        } catch (Throwable) {
            return null;
        }

        return $agency;
    }

    /** SEO changes waiting for approval plus Google drafts, per client. @return array<int, int> */
    private function pendingApprovals(int $agencyId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $counts = AgencySeoTask::query()->where('agency_workspace_id', $agencyId)->whereIn('business_id', $ids)
            ->where('status', TaskStatus::AwaitingApproval->value)
            ->selectRaw('business_id, count(*) as n')->groupBy('business_id')->pluck('n', 'business_id')->map(fn ($n): int => (int) $n)->all();

        $drafts = GbpPublishItem::query()->whereIn('business_id', $ids)->where('status', GbpPublishItem::STATUS_DRAFT)
            ->selectRaw('business_id, count(*) as n')->groupBy('business_id')->pluck('n', 'business_id');

        foreach ($drafts as $businessId => $n) {
            $counts[$businessId] = ($counts[$businessId] ?? 0) + (int) $n;
        }

        return $counts;
    }

    /** Business Intelligence's agency overview, keyed by client Workspace uid; empty when it is absent or off. */
    private function insights(int $agencyId): array
    {
        $overview = 'App\\Library\\Insights\\AgencyOverview';

        if (! class_exists($overview) || ! config('business_insights.enabled')) {
            return [];
        }

        return array_column(app($overview)->forAgency($agencyId)['clients'], null, 'workspace_uid');
    }

    /** Clients with a guided setup that is not finished (when that module is present). @return array<int, int> */
    private function openSetups(array $ids): array
    {
        if ($ids === [] || ! class_exists(GuidedSetupSession::class) || ! config('guided_setup.enabled')) {
            return [];
        }

        return GuidedSetupSession::query()->whereIn('business_id', $ids)
            ->whereNotIn('status', [GuidedSetupSession::ABANDONED, GuidedSetupSession::ACTIVATED])
            ->whereNull('activated_at')->pluck('business_id')->flip()->all();
    }

    /** This month's recorded SEO spend, only for someone allowed to spend it. */
    private function spending(Workspace $agency, User $user): ?array
    {
        try {
            $seo = app(AgencySeoContext::class);

            if (! $seo->maySpend($user, $agency)) {
                return null;
            }

            $spend = AgencyBudget::spend((int) $agency->id);
            $cap = $seo->settings((int) $agency->id)->monthly_cap_micros;

            return [
                'spent' => AgencyBudget::money($spend['actual']),
                'reserved' => AgencyBudget::money($spend['reserved']),
                'cap' => $cap === null ? null : AgencyBudget::money((int) $cap),
            ];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @return array<string, string> */
    private function links(Workspace $agency): array
    {
        $out = [];

        foreach ([
            'approvals' => 'customer.workspaces.agency.seo.approvals',
            'posts' => 'customer.workspaces.agency.seo.gbp',
            'seo' => 'customer.workspaces.agency.seo.index',
            'clients' => 'customer.workspaces.clients.index',
            'setup' => 'customer.guided-setup.agency.index',
        ] as $key => $name) {
            if (Route::has($name) && ($key !== 'setup' || config('guided_setup.enabled'))) {
                $out[$key] = route($name, [$agency->uid], false);
            }
        }

        return $out;
    }
}
