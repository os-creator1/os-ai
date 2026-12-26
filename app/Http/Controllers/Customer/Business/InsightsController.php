<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Growth\GrowthCategory;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\Growth\GrowthViewer;
use App\Library\Insights\DailyBriefing;
use App\Library\Insights\Events\EventIntelligence;
use App\Library\Insights\InsightBlocks;
use App\Library\Insights\InsightCoverage;
use App\Library\Insights\Revenue\RevenueOpportunities;
use App\Library\Insights\InsightFeed;
use App\Library\Insights\InsightReportService;
use App\Library\Insights\ReportPresenter;
use App\Library\Insights\SectionAccess;
use App\Library\Opportunity\Exceptions\InvalidOpportunityStateException;
use App\Library\Opportunity\Exceptions\InvalidSnoozeUntilException;
use App\Library\Opportunity\Exceptions\OpportunityEngineDisabledException;
use App\Library\Opportunity\OpportunityManager;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\BusinessInsightPreference;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use App\Library\Catalog\Exceptions\CatalogRuleException;
use App\Library\Insights\PackageEconomics;
use App\Library\Navigation\CustomerContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Business Intelligence surface and its JSON contract. Same gate chain as the
 * Growth Center (tenancy, active Business, AI COO entitlement, the
 * business_advisor capability, Location access before any aggregate), and the
 * whole surface is 404 while BUSINESS_INSIGHTS_ENABLED is off. It reads stored
 * results; its only writes are dismiss / snooze / resolve (through
 * OpportunityManager) and the person's own display preferences.
 */
class InsightsController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    public function __construct(
        private readonly InsightFeed $feed,
        private readonly DailyBriefing $briefing,
        private readonly InsightReportService $reports,
        private readonly ReportPresenter $presenter,
        private readonly SectionAccess $sections,
        private readonly OpportunityManager $manager,
        private readonly LocationAccessGuard $locationGuard,
        private readonly RevenueOpportunities $revenue,
        private readonly EventIntelligence $events,
        private readonly InsightCoverage $coverage,
        private readonly PackageEconomics $packages,
    ) {
    }

    public function today(Request $request, string $workspaceUid, string $businessUid): View
    {
        [$workspace, $business, $viewer] = $this->context($workspaceUid, $businessUid);

        $period = in_array($request->query('period'), InsightReportService::PERIODS, true) ? $request->query('period') : InsightReportService::WEEKLY;
        [$muted, $first] = $this->feed->preferences($business, $viewer->userId);
        // Business-wide figures: never for someone limited to some Locations.
        $sections = $viewer->fullAccess ? $this->sections->allowed($business, Auth::user()) : [];
        $groveRoute = 'customer.workspaces.businesses.grove.actions.prepare';

        return view('customer.business.insights.index', [
            'workspaceUid' => $workspace->uid,
            'businessUid' => $business->uid,
            'briefing' => $this->briefing->build($business, Auth::user(), $viewer, $workspace->uid),
            'feed' => $this->feed->top($business, $viewer, $workspace->uid, 5),
            'report' => $viewer->fullAccess ? $this->presentReport($business, $period) : null,
            'period' => $period,
            'categories' => GrowthCategory::cases(),
            'muted' => $muted,
            'prioritised' => $first,
            'revenue' => $sections === [] ? null : $this->revenue->analyse($business, $sections, null, 5),
            'events' => $sections === [] ? null : $this->events->analyse($business, $sections),
            'coverage' => $sections === [] ? [] : $this->coverage->for($business, $sections, $workspace->uid),
            // Internal costs and margins: every Location and Payments & Contracts, or nothing.
            'packages' => $this->maySeeCosts($sections) ? $this->packages->packages($business) : [],
            // Present only once the AI engine is installed and switched on; it owns preview and confirmation.
            'actionsUrl' => Route::has($groveRoute) && config('grove.api_enabled') ? route($groveRoute, [$workspace->uid, $business->uid], false) : null,
        ]);
    }

    public function feed(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        [$workspace, $business, $viewer] = $this->context($workspaceUid, $businessUid);

        $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:50']]);

        return response()->json($this->feed->top($business, $viewer, $workspace->uid, (int) ($request->query('limit') ?: 5)));
    }

    public function show(string $workspaceUid, string $businessUid, string $insightUid): JsonResponse
    {
        [$workspace, $business, $viewer] = $this->context($workspaceUid, $businessUid);

        return response()->json($this->feed->find($business, $viewer, $workspace->uid, $insightUid) ?? abort(404));
    }

    /** The records behind one open finding and what can be prepared for each. */
    public function actions(string $workspaceUid, string $businessUid, string $insightUid): JsonResponse
    {
        [$workspace, $business, $viewer] = $this->context($workspaceUid, $businessUid);

        return response()->json($this->feed->actionPlan($business, $viewer, $workspace->uid, $insightUid) ?? abort(404));
    }

    /** The Business's own direct costs for one package. Never shown to customers. */
    public function packageCosts(Request $request, string $workspaceUid, string $businessUid, string $itemUid)
    {
        [, $business, $viewer] = $this->context($workspaceUid, $businessUid);
        abort_unless($viewer->fullAccess && $this->maySeeCosts($this->sections->allowed($business, Auth::user())), 403);

        $data = $request->validate(array_fill_keys(array_keys(PackageEconomics::COSTS), ['nullable', 'string', 'max:15']));

        try {
            abort_unless($this->packages->save($business, $itemUid, $data, $viewer->userId), 404);
        } catch (CatalogRuleException $e) {
            throw ValidationException::withMessages(['costs' => $e->getMessage()]);
        }

        return $this->done($request, $workspaceUid, $businessUid, 'Package costs saved.');
    }

    /** @param  array<int, string>  $sections already empty for anyone limited to some Locations */
    private function maySeeCosts(array $sections): bool
    {
        $context = request()->attributes->get('customerContext');

        // Margins are the owner's own: never shown to someone viewing as the client.
        return ! ($context instanceof CustomerContext && $context->isViewingAsClient())
            && in_array('documents', $sections, true) && Auth::user()->can('payments_contracts');
    }

    public function briefing(string $workspaceUid, string $businessUid): JsonResponse
    {
        [$workspace, $business, $viewer] = $this->context($workspaceUid, $businessUid);

        return response()->json($this->briefing->build($business, Auth::user(), $viewer, $workspace->uid));
    }

    public function report(string $workspaceUid, string $businessUid, string $period): JsonResponse
    {
        [, $business, $viewer] = $this->context($workspaceUid, $businessUid);

        // Business-wide aggregates: never for someone limited to some Locations.
        abort_unless($viewer->fullAccess && in_array($period, InsightReportService::PERIODS, true), 404);

        return response()->json($this->presentReport($business, $period));
    }

    /** Revenue that needs attention, with a table and a bar chart in the AI workspace's block shape. */
    public function revenue(string $workspaceUid, string $businessUid): JsonResponse
    {
        [, $business, $viewer] = $this->context($workspaceUid, $businessUid);
        abort_unless($viewer->fullAccess, 404);

        $data = $this->revenue->analyse($business, $this->sections->allowed($business, Auth::user()));

        return response()->json($data + ['blocks' => InsightBlocks::revenue($data)]);
    }

    public function events(string $workspaceUid, string $businessUid): JsonResponse
    {
        [, $business, $viewer] = $this->context($workspaceUid, $businessUid);
        abort_unless($viewer->fullAccess, 404);

        $data = $this->events->analyse($business, $this->sections->allowed($business, Auth::user()));

        return response()->json($data === null ? ['applies' => false, 'blocks' => []] : $data + ['blocks' => InsightBlocks::events($data)]);
    }

    public function coverage(string $workspaceUid, string $businessUid): JsonResponse
    {
        [$workspace, $business, $viewer] = $this->context($workspaceUid, $businessUid);
        abort_unless($viewer->fullAccess, 404);

        return response()->json(['areas' => $this->coverage->for($business, $this->sections->allowed($business, Auth::user()), $workspace->uid)]);
    }

    /** Any range up to a year, computed on request. */
    public function range(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        [, $business, $viewer] = $this->context($workspaceUid, $businessUid);
        abort_unless($viewer->fullAccess, 404);

        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
        ]);
        [$from, $to] = [CarbonImmutable::parse($dates['from']), CarbonImmutable::parse($dates['to'])];

        if ($from->diffInDays($to) >= InsightReportService::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => 'Choose a range of one year or less.']);
        }

        return response()->json($this->presenter->presentRange(
            $this->reports->range($business, $from, $to),
            $this->sections->allowed($business, Auth::user()),
        ));
    }

    public function dismiss(Request $request, string $workspaceUid, string $businessUid, string $insightUid)
    {
        $request->validate(['reason' => ['nullable', Rule::in(array_keys(OpportunityManager::DISMISS_REASONS))]]);

        return $this->change($request, $workspaceUid, $businessUid, $insightUid, 'Dismissed.',
            fn ($row) => $this->manager->dismiss($row, Auth::user()->customer, $request->input('reason')));
    }

    /** "I've dealt with it": closes it; a later check brings it back only if the records still show the problem. */
    public function resolve(Request $request, string $workspaceUid, string $businessUid, string $insightUid)
    {
        return $this->change($request, $workspaceUid, $businessUid, $insightUid, 'Marked as handled.',
            fn ($row) => $this->manager->dismiss($row, Auth::user()->customer, 'already_handled'));
    }

    public function snooze(Request $request, string $workspaceUid, string $businessUid, string $insightUid)
    {
        $request->validate(['days' => ['required', 'integer', 'in:1,3,7,30']]);

        return $this->change($request, $workspaceUid, $businessUid, $insightUid, 'Snoozed.',
            fn ($row) => $this->manager->snooze($row, Auth::user()->customer, CarbonImmutable::now()->addDays((int) $request->input('days'))));
    }

    public function preferences(Request $request, string $workspaceUid, string $businessUid)
    {
        [, $business, $viewer] = $this->context($workspaceUid, $businessUid);

        $values = array_column(GrowthCategory::cases(), 'value');
        $data = $request->validate([
            'muted_categories' => ['sometimes', 'array'],
            'muted_categories.*' => [Rule::in($values)],
            'priority_categories' => ['sometimes', 'array'],
            'priority_categories.*' => [Rule::in($values)],
        ]);

        BusinessInsightPreference::query()->updateOrCreate(
            ['business_id' => $business->id, 'user_id' => $viewer->userId],
            [
                'muted_categories' => array_values($data['muted_categories'] ?? []),
                'priority_categories' => array_values($data['priority_categories'] ?? []),
            ],
        );

        return $this->done($request, $workspaceUid, $businessUid, 'Preferences saved.');
    }

    private function change(Request $request, string $workspaceUid, string $businessUid, string $insightUid, string $message, callable $apply)
    {
        [, $business, $viewer] = $this->context($workspaceUid, $businessUid);
        $row = $this->feed->row($business, $viewer, $insightUid) ?? abort(404);

        try {
            $apply($row);
        } catch (InvalidOpportunityStateException|InvalidSnoozeUntilException|OpportunityEngineDisabledException) {
            $error = 'That can\'t be changed right now.';

            return $request->expectsJson()
                ? response()->json(['message' => $error], 409)
                : redirect()->route('customer.workspaces.businesses.insights.index', [$workspaceUid, $businessUid])->withErrors(['insight' => $error]);
        }

        return $this->done($request, $workspaceUid, $businessUid, $message);
    }

    private function done(Request $request, string $workspaceUid, string $businessUid, string $message)
    {
        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : redirect()->route('customer.workspaces.businesses.insights.index', [$workspaceUid, $businessUid])
                ->with(['status' => 'success', 'message' => $message]);
    }

    private function presentReport(Business $business, string $period): array
    {
        return $this->presenter->present($this->reports->ensure($business, $period), $this->sections->allowed($business, Auth::user()));
    }

    /** @return array{0: Workspace, 1: Business, 2: GrowthViewer} */
    private function context(string $workspaceUid, string $businessUid): array
    {
        abort_unless((bool) config('business_insights.enabled', false), 404);

        [$workspace, $business] = $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::AiCooBasic->value);

        $this->authorize('business_advisor');

        return [$workspace, $business, GrowthViewer::resolve($this->locationGuard, (int) Auth::id(), $business)];
    }
}
