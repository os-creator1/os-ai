<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Models\AgencySeoClientSetting;
use App\Library\AgencySeo\Presets;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Agency\Concerns\AuthorizesAgencyWorkspace;
use App\Library\AgencySeo\AgencyBudget;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\AgencyView;
use App\Library\AgencySeo\Content\ContentTypes;
use App\Library\AgencySeo\GeoTrends;
use App\Library\AgencySeo\Google\GoogleSeoClient;
use App\Library\AgencySeo\Google\GoogleSeoConnector;
use App\Library\AgencySeo\Google\GoogleSeoError;
use App\Library\AgencySeo\Google\GoogleSeoSync;
use App\Library\AgencySeo\Research\KeywordResearchRunner;
use App\Library\AgencySeo\SpendGate;
use App\Models\AgencySeoContent;
use App\Library\AgencySeo\GeoScanner;
use App\Library\AgencySeo\KeywordResearch;
use App\Library\AgencySeo\MonthlyReports;
use App\Library\AgencySeo\RankPackage;
use App\Library\AgencySeo\StaticSeoPatch;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoActivity;
use App\Models\AgencySeoCompetitor;
use App\Models\AgencySeoGeoScan;
use App\Models\AgencySeoReportRecord;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use App\Repositories\Contracts\WorkspaceRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** The agency's SEO screens (read only; every change goes through AgencySeoActionController). */
class AgencySeoController extends Controller
{
    use AuthorizesAgencyWorkspace;

    public function __construct(
        private readonly WorkspaceRepository $workspaces,
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly AgencySeoContext $context,
        private readonly AgencyView $view,
        private readonly AgencySeoBoard $board,
    ) {}

    public function overview(Request $request, string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $days = in_array((int) $request->query('days'), [7, 30, 90], true) ? (int) $request->query('days') : 30;
        $clients = $this->view->clients($agency, $days);
        $rows = $this->board->rows($agency);
        $ids = $clients->keys()->all();
        $drafts = $ids === [] ? collect() : GbpPublishItem::query()->whereIn('business_id', $ids)->where('status', GbpPublishItem::STATUS_DRAFT)
            ->with('asset')->orderBy('business_id')->orderBy('id')->limit(200)->get();

        return $this->page('overview', $agency, [
            'days' => $days,
            'clients' => $clients,
            'kpis' => $this->view->kpis($agency, $clients, $days),
            'trends' => $this->view->trends($agency, $clients, $days),
            'pending' => $this->tasks($agency, $ids)->where('status', TaskStatus::AwaitingApproval->value)->limit(6)->get(),
            'recent' => AgencySeoActivity::query()->where('agency_workspace_id', $agency->id)->whereIn('business_id', $ids ?: [0])
                ->where('occurred_at', '>=', now()->startOfDay())->latest('occurred_at')->limit(8)->with('business:id,name')->get(),
            'rows' => $rows,
            'drafts' => $drafts,
            'publishingEnabled' => GbpPublisher::enabled(),
            'capped' => count($rows) >= AgencySeoBoard::MAX_BUSINESSES,
        ]);
    }

    public function approvals(Request $request, string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $clients = $this->view->clients($agency);
        $history = $request->query('view') === 'history';
        $statuses = $history
            ? [TaskStatus::Completed, TaskStatus::Verified, TaskStatus::Rejected, TaskStatus::Snoozed, TaskStatus::RolledBack, TaskStatus::Superseded]
            : [TaskStatus::AwaitingApproval, TaskStatus::Failed, TaskStatus::Blocked, TaskStatus::Approved, TaskStatus::Executing, TaskStatus::Scheduled];
        $order = array_flip(array_map(fn ($s) => $s->value, $statuses));
        $tasks = $this->tasks($agency, $clients->keys()->all())->whereIn('status', array_keys($order))->limit(300)->get();
        $tasks = $history ? $tasks->sortByDesc('updated_at')->values()
            : $tasks->sortBy(fn ($t) => [$order[$t->status->value], array_search($t->priority, ['critical', 'high', 'normal', 'low'], true), $t->id])->values();

        return $this->page('approvals', $agency, [
            'tasks' => $tasks, 'clients' => $clients, 'history' => $history,
            'maySpend' => $this->context->maySpend(Auth::user(), $agency),
        ]);
    }

    public function clients(string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);

        return $this->page('clients', $agency, ['clients' => $this->view->clients($agency)]);
    }

    public function client(Request $request, string $workspaceUid, string $businessUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $tabs = ['overview' => 'Overview', 'profile' => 'Google profile', 'rankings' => 'Rankings', 'website' => 'Website',
            'reviews' => 'Reviews', 'competitors' => 'Competitors', 'content' => 'Content', 'connections' => 'Connections & spending', 'activity' => 'Activity'];
        $tab = array_key_exists((string) $request->query('tab'), $tabs) ? $request->query('tab') : 'overview';
        $row = $this->view->clients($agency)->get($business->id);
        $tasks = $this->tasks($agency, [$business->id])->latest('id')->limit(100)->get();
        $keywords = $this->positions($business);
        $scans = AgencySeoGeoScan::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('status', 'completed')->latest('completed_at')->limit(20)->with('points')->get();
        $scan = $scans->firstWhere('id', (int) $request->query('scan')) ?? $scans->first();
        $previous = $scan ? $scans->first(fn ($s) => $s->id !== $scan->id && $s->keyword === $scan->keyword && $s->grid_size === $scan->grid_size && $s->completed_at < $scan->completed_at) : null;
        $geo = app(GeoScanner::class);

        $connector = app(GoogleSeoConnector::class);
        $google = [];
        if ($tab === 'connections') {
            foreach (GoogleSeoConnector::PRODUCTS as $product) {
                $connection = $connector->connection($business, $product);
                $properties = [];
                $error = null;
                if ($connection?->isActive()) {
                    try {
                        $properties = $connector->properties($business, $product);
                    } catch (GoogleSeoError $e) {
                        $error = $e->getMessage();
                    }
                }
                $google[$product->value] = ['connected' => (bool) $connection?->isActive(), 'properties' => $properties, 'error' => $error,
                    'selected' => DB::table('seo_google_properties')->where('business_id', $business->id)->where('product', $product->value)->first()];
            }
        }
        $gate = app(SpendGate::class);

        return $this->page('client', $agency, [
            'google' => $google, 'googleConfigured' => app(GoogleSeoClient::class)->configured(),
            'authorizations' => collect(['keyword_research', 'geo_schedule', 'ai_content', 'report_email'])
                ->mapWithKeys(fn ($k) => [$k => $gate->active((int) $agency->id, (int) $business->id, $k)])->all(),
            'spent' => collect(['keyword_research', 'geo_schedule', 'ai_content'])->mapWithKeys(fn ($k) => [$k => SpendGate::spentThisMonth((int) $agency->id, $k, (int) $business->id)])->all(),
            'research' => ['available' => app(KeywordResearchRunner::class)->available(), 'estimate' => KeywordResearchRunner::estimate()],
            'metrics' => KeywordResearchRunner::metrics((int) $business->id),
            'traffic' => GoogleSeoSync::summary((int) $business->id, now()->subDays(28), now()),
            'trends' => GeoTrends::series((int) $business->id), 'geoCompetitors' => GeoTrends::competitors((int) $business->id),
            'contents' => AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->orderBy('scheduled_for')->limit(60)->get(),
            'business' => $business, 'tabs' => $tabs, 'tab' => $tab, 'row' => $row, 'facts' => $row['facts'] ?? null,
            'tasks' => $tasks, 'keywords' => $keywords,
            'suggestions' => isset($row['facts']) ? KeywordResearch::candidates($row['facts']) : [],
            'scans' => $scans, 'scan' => $scan, 'previous' => $previous,
            'geo' => ['available' => $geo->available(), 'costs' => collect(GeoScanner::SIZES)->mapWithKeys(fn ($s) => [$s => $geo->cost($s)])->all()],
            'competitors' => AgencySeoCompetitor::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->orderBy('excluded')->orderBy('name')->get(),
            'activity' => AgencySeoActivity::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->latest('occurred_at')->limit(60)->get(),
            'settings' => $this->context->clientSettings((int) $agency->id, (int) $business->id),
            'maySpend' => $this->context->maySpend(Auth::user(), $agency),
        ]);
    }

    public function rankings(string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $clients = $this->view->clients($agency);
        $scans = AgencySeoGeoScan::query()->where('agency_workspace_id', $agency->id)->whereIn('business_id', $clients->keys()->all() ?: [0])
            ->where('status', 'completed')->latest('completed_at')->limit(30)->with('points')->get();
        $package = app(RankPackage::class);

        return $this->page('rankings', $agency, [
            'clients' => $clients, 'scans' => $scans,
            'perCheck' => $package->costPerCheck(), 'spend' => AgencyBudget::spend((int) $agency->id),
            'geoAvailable' => app(GeoScanner::class)->available(),
        ]);
    }

    public function keywords(string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $clients = $this->view->clients($agency);
        $rows = [];
        foreach ($clients as $id => $client) {
            if ($client['facts'] === null) {
                continue;
            }
            $positions = collect($client['facts']['rank']['keywords'] ?? [])->keyBy(fn ($k) => mb_strtolower($k['phrase']));
            foreach (KeywordResearch::candidates($client['facts']) as $candidate) {
                $p = $positions->get(mb_strtolower($candidate['phrase']));
                $rows[] = $candidate + ['client' => $client['business'], 'previous' => $p['previous'] ?? null];
            }
        }

        return $this->page('keywords', $agency, ['rows' => $rows, 'clients' => $clients]);
    }

    public function content(Request $request, string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $clients = $this->view->clients($agency);
        $ids = $clients->keys()->all() ?: [0];
        $start = now()->startOfDay();
        $gbp = DB::table('gbp_publish_items')->whereIn('business_id', $ids)->whereIn('status', ['draft', 'approved', 'sending', 'published', 'failed'])
            ->where(fn ($q) => $q->where('created_at', '>=', now()->subDays(30))->orWhere('published_at', '>=', now()->subDays(30)))
            ->orderByDesc('id')->limit(200)->get(['uid', 'business_id', 'kind', 'status', 'body', 'published_at', 'approved_at', 'created_at'])
            ->map(fn ($r) => ['business_id' => $r->business_id, 'type' => $r->kind === 'photo' ? 'ph' : 'gbp',
                'label' => $r->kind === 'photo' ? 'Photo' : ($r->kind === 'post' ? 'Google post' : 'Review reply'),
                'title' => $r->body ?: 'Website photo', 'date' => Carbon::parse($r->published_at ?? $r->approved_at ?? $r->created_at),
                'status' => ['draft' => 'Pending approval', 'approved' => 'Scheduled', 'sending' => 'Scheduled', 'published' => 'Published', 'failed' => 'Failed'][$r->status]]);
        $articles = DB::table('website_articles')->whereIn('business_id', $ids)->where('status', '!=', 'archived')
            ->orderByDesc('id')->limit(200)->get(['uid', 'business_id', 'title', 'status', 'scheduled_at', 'published_at', 'created_at'])
            ->map(fn ($r) => ['business_id' => $r->business_id, 'type' => 'art', 'label' => 'Article', 'title' => $r->title,
                'date' => Carbon::parse($r->scheduled_at ?? $r->published_at ?? $r->created_at),
                'status' => ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'published' => 'Published'][$r->status] ?? ucfirst($r->status)]);

        $drafts = AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->whereIn('business_id', $ids)->whereNull('published_at')
            ->where('scheduled_for', '>=', $start->copy()->startOfWeek()->toDateString())->orderBy('scheduled_for')->limit(500)->get()
            ->map(fn (AgencySeoContent $c) => ['business_id' => $c->business_id, 'type' => $c->type === 'gbp_post' ? 'gbp' : 'art', 'label' => ContentTypes::label($c->type),
                'title' => $c->title, 'date' => $c->scheduled_for, 'status' => 'Pending approval']);

        return $this->page('content', $agency, [
            'items' => $gbp->concat($articles)->concat($drafts)->sortBy('date')->values(), 'clients' => $clients,
            'calendarStart' => $start->copy()->startOfWeek(), 'ideas' => $this->tasks($agency, $clients->keys()->all())
                ->where(fn ($q) => $q->where('rule_id', 'WEB-PAGE')->orWhere('rule_id', 'like', 'CONT-%'))->whereIn('status', [TaskStatus::AwaitingApproval->value, TaskStatus::Blocked->value])->limit(60)->get(),
            'listView' => $request->query('view') === 'list',
        ]);
    }

    public function reviews(string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $clients = $this->view->clients($agency);
        $ids = $clients->keys()->all() ?: [0];
        $since = now()->subDays(30);
        $requests = DB::table('seo_review_requests')->whereIn('business_id', $ids)->where('requested_at', '>=', $since)
            ->groupBy('business_id')->pluck(DB::raw('count(*)'), 'business_id');
        $replies = DB::table('gbp_publish_items')->whereIn('business_id', $ids)->where('kind', 'review_reply')
            ->whereIn('status', ['draft', 'published'])->groupBy('business_id', 'status')
            ->get(['business_id', 'status', DB::raw('count(*) as n'), DB::raw('avg(review_rating) as rating')])->groupBy('business_id');

        return $this->page('reviews', $agency, [
            'clients' => $clients, 'requests' => $requests, 'replies' => $replies,
            'pending' => $this->tasks($agency, $clients->keys()->all())->whereIn('rule_id', ['REV-REPLY', 'REV-AUTO', 'REV-LINK'])
                ->whereIn('status', [TaskStatus::AwaitingApproval->value, TaskStatus::Blocked->value])->limit(100)->get(),
        ]);
    }

    public function reports(Request $request, string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $clients = $this->view->clients($agency);
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month') : now()->subMonthNoOverflow()->format('Y-m');

        return $this->page('reports', $agency, [
            'clients' => $clients, 'month' => $month,
            'reports' => AgencySeoReportRecord::query()->where('agency_workspace_id', $agency->id)->where('month', $month)->get()->keyBy('business_id'),
        ]);
    }

    public function activity(Request $request, string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $clients = $this->view->clients($agency);
        $client = $clients->first(fn ($c) => $c['business']->uid === $request->query('client'));
        $items = AgencySeoActivity::query()->where('agency_workspace_id', $agency->id)
            ->whereIn('business_id', $client ? [$client['business']->id] : ($clients->keys()->all() ?: [0]))
            ->latest('occurred_at')->latest('id')->with('business:id,name,uid')->paginate(50)->withQueryString();

        return $this->page('activity', $agency, ['items' => $items, 'clients' => $clients, 'selected' => $client['business']->uid ?? null,
            'tasks' => AgencySeoTask::query()->whereIn('id', $items->pluck('task_id')->filter()->all())->get()->keyBy('id')]);
    }

    /** Presets: what each costs, which clients have one, and the estimated total before anything is switched on. */
    public function presets(Request $request, string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $id = (int) $agency->id;
        $presets = app(Presets::class);
        $input = $request->validate(['preset' => ['nullable', 'in:'.implode(',', array_keys(Presets::all()))],
            'clients' => ['array', 'max:300'], 'clients.*' => ['string', 'max:64'], 'ai' => ['nullable', 'boolean'], 'email' => ['nullable', 'boolean']]);
        $clients = $this->view->clients($agency);
        $preview = null;
        if (! empty($input['preset']) && ! empty($input['clients'])) {
            $chosen = $clients->filter(fn ($row) => in_array($row['business']->uid, $input['clients'], true));
            $each = $presets->estimate($input['preset'], $request->boolean('ai'));
            $others = $presets->committed($id, $chosen->map(fn ($row) => $row['business']->id)->values()->all());
            $preview = ['preset' => $input['preset'], 'ai' => $request->boolean('ai'), 'email' => $request->boolean('email'),
                'chosen' => $chosen, 'each' => $each, 'others' => $others, 'total' => $others + $each['total'] * $chosen->count(),
                'cap' => $presets->clientCap($input['preset'], $request->boolean('ai'))];
        }

        return $this->page('presets', $agency, [
            'definitions' => Presets::all(),
            'estimates' => collect(Presets::all())->map(fn ($p, $key) => $presets->estimate($key, false))->all(),
            'aiEstimate' => (int) config('agency_seo.preset_ai_monthly_micros'),
            'clients' => $clients,
            'assigned' => AgencySeoClientSetting::query()->where('agency_workspace_id', $id)->get()->keyBy('business_id'),
            'committed' => $presets->committed($id), 'limit' => $presets->limit($id),
            'platformLimit' => Presets::platformLimit(),
            'policy' => $this->context->settings($id)->preset_policy,
            'preview' => $preview,
            'selected' => $request->boolean('all') ? $clients->map(fn ($row) => $row['business']->uid)->values()->all() : ($input['clients'] ?? []),
            'isOwner' => $this->context->maySpend(Auth::user(), $agency),
        ]);
    }

    public function automation(string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);

        return $this->page('automation', $agency, [
            'settings' => $this->context->settings((int) $agency->id), 'clients' => $this->view->clients($agency),
            'spend' => AgencyBudget::spend((int) $agency->id), 'perCheck' => app(RankPackage::class)->costPerCheck(),
            'geoCost' => app(GeoScanner::class)->cost(5), 'isOwner' => $this->context->maySpend(Auth::user(), $agency),
            'publishingEnabled' => GbpPublisher::enabled(), 'geoAvailable' => app(GeoScanner::class)->available(),
            'rankEnabled' => (bool) config('seo.rank_tracking.enabled'),
            'googleConfigured' => app(GoogleSeoClient::class)->configured(), 'researchAvailable' => app(KeywordResearchRunner::class)->available(),
        ]);
    }

    /** The overrides file for one hosted site, with every approved change that is not live yet. */
    public function patch(string $workspaceUid, string $businessUid, StaticSeoPatch $patch)
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $tasks = $this->tasks($agency, [$business->id])->where('action_type', 'static_patch')->where('status', TaskStatus::Blocked->value)
            ->whereNotNull('executed_at')->get();
        abort_if($tasks->isEmpty(), 404);
        $site = (string) $tasks->first()->payload['site'];
        abort_unless($patch->supported($site), 404);

        return response($patch->contents($site, $tasks), 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="_seo_overrides.json"',
        ]);
    }

    /** Public, unauthenticated: a report opened with its private link. */
    public function shared(string $token, MonthlyReports $reports): View
    {
        $report = $reports->byToken($token) ?? abort(404);

        return view('customer.agency.seo-report', ['report' => $report->data, 'public' => true,
            'gbp' => config('gbp_autopilot.report.shared_link') ? \App\Library\GbpAutopilot\Performance::forReport($report) : null, 'pdfUrl' => route('agency-seo.shared-report.pdf', [$token])]);
    }

    private function business(Workspace $agency, string $uid): Business
    {
        return $this->board->business($agency, $uid) ?? abort(404);
    }

    /** @param  list<int>  $businessIds */
    private function tasks(Workspace $agency, array $businessIds): \Illuminate\Database\Eloquent\Builder
    {
        return AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->whereIn('business_id', $businessIds ?: [0])->with('business:id,uid,name');
    }

    /** Newest and previous map position per tracked search. */
    private function positions(Business $business): \Illuminate\Support\Collection
    {
        $rows = DB::table('seo_rank_observations as o')->join('seo_rank_targets as t', 't.id', '=', 'o.seo_rank_target_id')
            ->join('seo_keywords as k', 'k.id', '=', 't.seo_keyword_id')->where('o.business_id', $business->id)
            ->where('o.checked_at', '>=', now()->subDays(120))->orderByDesc('o.checked_at')->orderByDesc('o.id')->limit(2000)
            ->get(['o.seo_rank_target_id as target', 'o.check_type', 'o.status', 'o.position', 'o.checked_at', 'k.phrase', 't.tracking_state']);
        $value = fn ($o) => $o && $o->status === 'found' ? (int) $o->position : null;

        return $rows->groupBy('target')->map(function ($series) use ($value) {
            $local = $series->where('check_type', 'local')->values();
            $organic = $series->where('check_type', 'organic')->values();

            return ['phrase' => $series->first()->phrase, 'tracking' => $series->first()->tracking_state === 'tracking',
                'map' => $value($local->get(0)), 'map_before' => $value($local->get(1)), 'organic' => $value($organic->get(0)),
                'checked' => $series->first()->checked_at, 'history' => $local->take(12)->reverse()->map($value)->values()->all()];
        })->sortBy(fn ($k) => $k['map'] ?? 999)->values();
    }

    private function page(string $name, Workspace $agency, array $data): View
    {
        return view('customer.agency.seo.'.$name, $data + [
            'agencyWorkspace' => $agency,
            'seoSettings' => $this->context->settings((int) $agency->id),
        ]);
    }
}
