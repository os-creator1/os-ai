<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Automation\Workflow\WorkflowStatus;
use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesAutomationWorkflows;
use App\Http\Controllers\Customer\Business\Concerns\WorkflowFeatureQueryScope;
use App\Http\Controllers\Customer\CustomerBaseController;

use App\Library\Merge\MergeFieldRegistry;
use App\Http\Requests\Automations\Workflow\StoreWorkflowRequest;
use App\Library\Automation\Workflow\Contracts\WorkflowLifecycle;
use App\Library\Automation\Workflow\WorkflowCompiler;
use App\Library\Automation\Workflow\WorkflowDraftService;
use App\Library\Automation\Workflow\WorkflowLocationAuthority;
use App\Library\Automation\Workflow\WorkflowReferenceCatalogLoader;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Automations V2-E — the workflow itself: list, "New workflow", create, show,
 * settings, and the three status changes (§20.2).
 *
 * THIN BY CONSTRUCTION. Creating a workflow and its first draft is
 * WorkflowDraftService's; pausing, resuming and archiving go through the
 * WorkflowLifecycle contract (§20 "Between A and E"). Resume's after-commit
 * RedispatchHeldEnrollments happens inside that service — this controller never
 * dispatches enrollment work itself.
 *
 * PAGES AND DATA FROM THE SAME ROUTES. V2-D's builder is a client of these
 * endpoints: a person navigating to the list, the builder or "New workflow" is
 * served V2-D's views with exactly the props those views document, while the
 * builder's own fetch calls (Accept: application/json) get JSON. Response bodies
 * are FLAT — `{revision, errors}`, `{workflow, redirect}` — because that is the
 * shape §20.2 fixes and the shape V2-D's JavaScript reads; an envelope here
 * would silently hide every validation error from the builder.
 */
class AutomationWorkflowsController extends CustomerBaseController
{
    use ResolvesAutomationWorkflows;

    /** One page of a Business's workflows. */
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly WorkflowDraftService $drafts,
        private readonly WorkflowCompiler $compiler,
        private readonly WorkflowReferenceCatalogLoader $catalogs,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly WorkflowLocationAuthority $locationAuthority,
        private readonly \App\Library\Automation\Workflow\WorkflowCapabilities $capabilities,
    ) {
    }

    /**
     * Named listing(), not index(): CustomerBaseController::index() takes no
     * parameters, and overriding it with a different signature is fatal — the
     * same reason B4's controller uses this name.
     */
    public function listing(string $workspaceUid, string $businessUid): mixed
    {
        return $this->respond(function () use ($workspaceUid, $businessUid): mixed {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);

            // §18 "One query with withCount / latest-run subselect; paginated":
            // whether each row has an open draft is a subselect on the page
            // query itself, not a second query and never one per row.
            $visible = AutomationWorkflow::query()->where('business_id', (int) $business->id);

            // Only the workflows this actor may operate (their Location reach), in
            // the page query itself. Their reach is shared authority, not feature SQL.
            WorkflowFeatureQueryScope::shared(
                fn () => $this->locationAuthority->restrictListing($visible, (int) Auth::id(), $business),
            );

            $filter = $this->requestedFilter();
            $term = trim((string) request()->query('q', ''));
            $like = '%' . addcslashes(mb_substr($term, 0, 100), '%_\\') . '%';

            // ONE grouped statement answers both questions the page needs: how many
            // workflows exist per state (the summary, banner and filter chips count the
            // WHOLE visible set, so they stay true while a filter or search narrows the
            // list), and how many of them match the search (the list's own total, so
            // pagination needs no second count).
            [$counts, $matching] = $this->statusCounts($visible, $term === '' ? null : $like);

            $filtered = clone $visible;

            if ($filter !== null) {
                $filtered->where('automation_workflows.status', $filter->value);
            }

            if ($term !== '') {
                $filtered->where('automation_workflows.name', 'like', $like);
            }

            $total = $filter !== null ? $matching[$filter->value] : array_sum($matching);
            $currentPage = max(1, \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPage());

            $rows = $total === 0 ? collect() : $filtered
                ->withExists(['versions as has_open_draft' => fn ($query) => $query
                    ->where('state', \App\Enums\Automation\Workflow\WorkflowVersionState::Draft->value)])
                // Where each LIVE version applies, as a subselect on the page query
                // (no second query, never one per row): the Location it is bound
                // to, or null for the whole business.
                ->addSelect(\Illuminate\Support\Facades\DB::raw(
                    "(SELECT CASE sv.scope_mode
                        WHEN 'one' THEN (SELECT COALESCE(NULLIF(sl.name, ''), 'Unnamed location') FROM business_locations sl WHERE sl.id = sv.business_location_id)
                        WHEN 'selected' THEN (SELECT GROUP_CONCAT(COALESCE(NULLIF(sl.name, ''), 'Unnamed location') ORDER BY sl.name, sl.id SEPARATOR ', ')
                            FROM automation_workflow_version_locations vl JOIN business_locations sl ON sl.id = vl.business_location_id WHERE vl.version_id = sv.id)
                        ELSE NULL END
                      FROM automation_workflow_versions sv WHERE sv.id = automation_workflows.published_version_id LIMIT 1) AS scope_location_name",
                ))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->forPage($currentPage, self::PAGE_SIZE)
                ->get();

            $page = new \Illuminate\Pagination\LengthAwarePaginator($rows, $total, self::PAGE_SIZE, $currentPage, [
                'path' => \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPath(),
                'query' => request()->query(),
            ]);

            if (! request()->wantsJson()) {
                return view('customer.Automations.Workflows.index', [
                    'workspaceUid' => $workspaceUid,
                    'businessUid' => $businessUid,
                    'basePath' => $this->basePath($workspaceUid, $businessUid),
                    'workflows' => $page,
                    'counts' => $counts,
                    'activeFilter' => $filter?->value,
                    'searchTerm' => $term,
                    'issueCounts' => $this->publishIssueCounts($business, $page->items()),
                    'timezone' => (string) ($business->timezone ?: config('app.timezone', 'UTC')),
                ]);
            }

            return response()->json([
                'workflows' => $page->getCollection()
                    ->map(fn (AutomationWorkflow $w): array => $this->summary($w, (bool) $w->has_open_draft))
                    ->values(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                ],
            ]);
        });
    }

    /**
     * "New workflow" — the chooser V2-D's list links to at `{basePath}/new`.
     *
     * Not in §20.2's table, and added for exactly one reason: the merged builder's
     * primary call to action points here. Without it that button would fall
     * through to `GET /{workflowUid}` with uid "new" and 404. It is registered
     * before the wildcard for the same reason.
     */
    public function create(
        string $workspaceUid,
        string $businessUid,
        \App\Library\Navigation\CustomerShellComposer $shell,
        \App\Library\Navigation\CustomerMenuBuilder $menu,
    ): mixed {
        return $this->respond(function () use ($workspaceUid, $businessUid, $shell, $menu): mixed {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);

            return view('customer.Automations.Workflows.chooser', [
                'workspaceUid' => $workspaceUid,
                'businessUid' => $businessUid,
                'basePath' => $this->basePath($workspaceUid, $businessUid),
                // A recipe the account cannot run is shown disabled, with the reason.
                'capabilities' => $this->capabilities->forBusiness($business),
                // Where a missing capability can be fixed — only destinations the
                // permission-aware Settings hub already offers this person.
                'setupLinks' => $this->setupLinks($shell, $menu),
            ]);
        });
    }

    /** @return array<string, string> capability => URL, for the ones this user may open */
    private function setupLinks(
        \App\Library\Navigation\CustomerShellComposer $shell,
        \App\Library\Navigation\CustomerMenuBuilder $menu,
    ): array {
        $user = Auth::user();
        $context = $shell->currentContext($user);
        $byKey = ['text-messaging' => 'sms', 'email' => 'email', 'payments' => 'payments'];
        $links = [];

        foreach ($menu->settingsSections($context, $user, $shell->currentMenuEntitlements($context)) as $section) {
            foreach ($section['items'] as $item) {
                if (isset($byKey[$item->key]) && $item->url !== null) {
                    $links[$byKey[$item->key]] = $item->url;
                }
            }
        }

        return $links;
    }

    /** 201 with `{workflow, redirect}` — the two keys V2-D's chooser reads. */
    public function store(string $workspaceUid, string $businessUid): mixed
    {
        return $this->respond(function () use ($workspaceUid, $businessUid): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);

            $request = $this->validated(StoreWorkflowRequest::class);

            $workflow = $this->drafts->createWorkflowWithDraft(
                $business,
                (string) $request->validated('name'),
                WorkflowTriggerType::from((string) $request->validated('trigger_type')),
                (int) Auth::id(),
            );

            return response()->json([
                'workflow' => $this->summary($workflow),
                'redirect' => $this->basePath($workspaceUid, $businessUid) . '/' . $workflow->uid,
            ], 201);
        });
    }

    /**
     * The builder shell for a person; the workflow's identity for a client.
     *
     * The page needs a document to edit, so it opens the draft through
     * ensureDraft() — see AutomationWorkflowDraftController for why that write
     * behind a GET is deliberate. An ARCHIVED workflow is the exception: it is
     * shown from its published document and never given a draft, so viewing a
     * finished workflow cannot resurrect an editable copy of it.
     */
    public function show(string $workspaceUid, string $businessUid, string $workflowUid): mixed
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): mixed {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $workflow = $this->resolveWorkflow($business, $workflowUid);

            if (request()->wantsJson()) {
                return response()->json(['workflow' => $this->summary($workflow)]);
            }

            $version = $workflow->status === WorkflowStatus::Archived
                ? $this->publishedVersion($workflow)
                : $this->drafts->ensureDraft($workflow);

            abort_if($version === null, 404);

            // ONE Business catalog, read once and used twice. The same object that
            // answers the compiler's group/field reference checks supplies the
            // Builder's pickers, so the page cannot offer a field the validator
            // would judge against different rows, and reference validation costs
            // no query of its own however many steps or conditions reference
            // contact data. The Business scoping and the phone-field exclusion
            // both live in the catalog itself (#290), not here.
            $catalog = $this->catalogs->forBusiness($business);

            // The actor's Location reach, read ONCE (the Business's own Locations are
            // already in the catalog, so "Whole business" costs no further read).
            $reach = WorkflowFeatureQueryScope::shared(
                fn (): array => $this->locationAuthority->reachableIds((int) Auth::id(), $business),
            );

            return view('customer.Automations.Workflows.builder', [
                'workspaceUid' => $workspaceUid,
                'businessUid' => $businessUid,
                'basePath' => $this->basePath($workspaceUid, $businessUid),
                'workflow' => $workflow,
                'draft' => [
                    'definition' => $version->definition ?? [],
                    'revision' => (int) $version->definition_revision,
                    'errors' => $this->compiler->validate($version, $catalog),
                ],
                'contactGroups' => $catalog->groups(),
                'dateFields' => $catalog->dateFields(),
                'writableFields' => $catalog->writableFields(),
                // "Opportunity moves stage" pickers — the same read, CRM half.
                'crmPipelines' => $catalog->pipelines(),
                'crmStages' => $catalog->stages(),
                'tags' => $catalog->tags(),
                'forms' => $catalog->forms(),
                // "Notify your team": the staff of THIS business the owner may choose, and who has no mobile / email on file.
                'staff' => $this->staffRoster($business),
                'callStaff' => $this->callStaffRoster($business),
                'voiceNumbers' => app(\App\Library\Voice\CustomerCallPlacer::class)->callingChoices($business),
                'businessName' => (string) $business->name,
                // Business-wide Custom Fields for If/Else conditions (by stable key),
                // and the canonical merge-field picker. Opportunity / Appointment
                // groups are deferred: the builder reveals them only when the
                // workflow's trigger supplies those facts.
                'customFields' => $this->customFieldCatalog($catalog),
                'mergeFieldPicker' => app(MergeFieldRegistry::class)->picker(
                    $business,
                    [MergeFieldRegistry::GROUP_CONTACT, MergeFieldRegistry::GROUP_CUSTOM, MergeFieldRegistry::GROUP_BUSINESS, MergeFieldRegistry::GROUP_LOCATION],
                    [MergeFieldRegistry::GROUP_OPPORTUNITY, MergeFieldRegistry::GROUP_APPOINTMENT],
                    $catalog->customFields(),
                ),
                // The resources the link and document actions point at — the same read.
                // A booking type belongs to one Location, so only the ones THIS actor's
                // reach covers are offered (the server refuses the rest at save).
                'bookingTypes' => array_values(array_filter(
                    $catalog->bookingTypes(),
                    fn (array $type): bool => in_array((int) $type['location_id'], $reach, true),
                )),
                'catalogItems' => $catalog->catalogItems(),
                // What the account can actually use (entitlements, a texting number, a
                // mailbox, a Stripe account), so the builder offers only what will run.
                'capabilities' => $this->capabilities->forBusiness($business),
                'currency' => (string) $business->currency_code,
                // The scope picker — Locations of THIS Business, from the same read,
                // narrowed to the ones THIS actor may bind to (the platform Location
                // ACL), and whether they may also choose "Whole business" (only an
                // actor who reaches every Location). The server re-checks both at
                // save and publish; this only stops the UI offering what it would refuse.
                'locations' => $this->locationAuthority->pickerLocations($reach, $catalog->locations()),
                'locationScope' => ['businessWide' => $this->locationAuthority->coversAll($reach, array_column($catalog->locations(), 'id'))],
            ]);
        });
    }

    /**
     * Who "Call me, then call the lead" may ring: the same people the team can be alerted (this business's owner and members with
     * access), each flagged with whether they may place calls and whether a signed-in phone can be rung.
     *
     * @return list<array{id: int, name: string, can_call: bool, has_app: bool}>
     */
    private function callStaffRoster(\App\Models\Business $business): array
    {
        $out = [];
        $authority = app(\App\Library\Voice\CallingAuthority::class);
        $recipients = app(\App\Library\Mobile\MobileRecipients::class);

        foreach (app(\App\Library\Automation\Workflow\Executors\InternalNotificationNodeExecutor::class)->recipients($business) as $user) {
            $out[] = [
                'id' => (int) $user->id,
                'name' => trim($user->first_name . ' ' . $user->last_name) ?: (string) $user->email,
                'can_call' => $authority->mayCall($user, $business),
                'has_app' => $recipients->pushDevicesFor($user)->isNotEmpty(),
            ];
        }

        return $out;
    }

    /**
     * @return list<array{id: int, name: string, role: string, is_self: bool, has_email: bool, has_mobile: bool, add_number_url: ?string}>
     */
    private function staffRoster(\App\Models\Business $business): array
    {
        $out = [];
        $recipients = app(\App\Library\Automation\Workflow\Executors\InternalNotificationNodeExecutor::class)->recipients($business);

        // Role as the team page words it: the Business owner, else the member's workspace role.
        $roles = [];

        if ($business->workspace !== null) {
            foreach (app(\App\Repositories\Contracts\WorkspaceMembershipRepository::class)->activeForWorkspace($business->workspace) as $membership) {
                $roles[(int) $membership->user_id] = ucfirst((string) ($membership->role instanceof \BackedEnum ? $membership->role->value : $membership->role));
            }
        }

        foreach ($recipients as $user) {
            $isSelf = (int) $user->id === (int) Auth::id();

            $out[] = [
                'id' => (int) $user->id,
                'name' => trim($user->first_name . ' ' . $user->last_name) ?: (string) $user->email,
                'role' => (int) $user->id === (int) $business->customer_id ? 'Owner' : ($roles[(int) $user->id] ?? 'Team member'),
                'is_self' => $isSelf,
                'has_email' => trim((string) $user->email) !== '',
                'has_mobile' => trim((string) ($user->customer?->phone ?? '')) !== '',
                // A mobile number is the person's own account detail: only they can add theirs.
                'add_number_url' => $isSelf ? route('user.account') : null,
            ];
        }

        return $out;
    }

    /**
     * The Business's Custom Fields as the builder's condition picker needs them:
     * stable key, label, type family and (for dropdowns) option ids and labels.
     * Read from the ONE Business catalog statement the page already runs, so the
     * Builder's feature-owned query budget (§18) is unchanged.
     *
     * @return list<array<string, mixed>>
     */
    private function customFieldCatalog($catalog): array
    {
        return array_map(fn (array $row): array => $row + [
            'family' => \App\Enums\CustomFields\CustomFieldType::from($row['type'])->conditionFamily(),
        ], $catalog->customFields());
    }

    /**
     * The settings tab: the behavioural rules of the LIVE version, which are the
     * ones journeys actually follow, beside the draft's when one exists. Policies
     * live on the version rather than the workflow (§7.5, C2), so showing only one
     * would hide the difference a publish is about to make.
     */
    public function settings(string $workspaceUid, string $businessUid, string $workflowUid): mixed
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $workflow = $this->resolveWorkflow($business, $workflowUid);

            return response()->json([
                'workflow' => $this->summary($workflow),
                'published' => $this->versionRules($this->publishedVersion($workflow)),
                'draft' => $this->versionRules($workflow->draftVersion()),
            ]);
        });
    }

    /**
     * The Business's Email & SMS snippets for the Send SMS / Send email "Use a snippet" picker. Fetched when a step is opened,
     * not at builder load, so the builder's own query budget is unchanged.
     */
    public function snippets(string $workspaceUid, string $businessUid, string $workflowUid): mixed
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): mixed {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $this->resolveWorkflow($business, $workflowUid);

            return response()->json(['snippets' => app(\App\Library\Snippets\MessageSnippetManager::class)->list($business)
                ->map(fn (\App\Models\MessageSnippet $snippet): array => ['uid' => $snippet->uid] + \App\Library\Snippets\SnippetStepContent::snapshotOf($snippet))
                ->values()->all()]);
        });
    }

    public function pause(string $workspaceUid, string $businessUid, string $workflowUid): mixed
    {
        return $this->transition($workspaceUid, $businessUid, $workflowUid, fn (AutomationWorkflow $w) => $this->lifecycle->pause($w));
    }

    public function resume(string $workspaceUid, string $businessUid, string $workflowUid): mixed
    {
        return $this->transition($workspaceUid, $businessUid, $workflowUid, fn (AutomationWorkflow $w) => $this->lifecycle->resume($w));
    }

    public function archive(string $workspaceUid, string $businessUid, string $workflowUid): mixed
    {
        return $this->transition($workspaceUid, $businessUid, $workflowUid, fn (AutomationWorkflow $w) => $this->lifecycle->archive($w));
    }

    /**
     * Run one lifecycle change and report what actually happened.
     *
     * The service deliberately treats an inapplicable change — pausing a draft,
     * resuming something already live — as a no-op rather than an error, so that
     * a double click is harmless. This reports the resulting status and whether
     * it moved, instead of claiming a change that did not occur.
     *
     * @param \Closure(AutomationWorkflow): void $change
     */
    private function transition(string $workspaceUid, string $businessUid, string $workflowUid, \Closure $change): mixed
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid, $change): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $workflow = $this->resolveWorkflow($business, $workflowUid);

            $before = $workflow->status;
            $change($workflow);
            $after = $workflow->fresh();

            return response()->json([
                'workflow' => $this->summary($after),
                'changed' => $before !== $after->status,
            ]);
        });
    }

    private function basePath(string $workspaceUid, string $businessUid): string
    {
        return route('customer.workspaces.businesses.automations.workflows.index', [$workspaceUid, $businessUid], false);
    }

    private function publishedVersion(AutomationWorkflow $workflow): ?AutomationWorkflowVersion
    {
        if ($workflow->published_version_id === null) {
            return null;
        }

        return AutomationWorkflowVersion::query()
            ->where('workflow_id', (int) $workflow->id)
            ->whereKey((int) $workflow->published_version_id)
            ->first();
    }

    /**
     * Workflows by lifecycle state over everything this actor may see (not one page),
     * and, in the same statement, how many of each state match the name search.
     *
     * @return array{0: array<string, int>, 1: array<string, int>}
     *         [counts keyed by every WorkflowStatus value plus `total`, matches keyed by status value]
     */
    private function statusCounts(\Illuminate\Database\Eloquent\Builder $visible, ?string $like): array
    {
        $rows = (clone $visible)
            ->reorder()
            ->selectRaw(
                'automation_workflows.status as status, COUNT(*) as aggregate, SUM(' . ($like === null ? '1' : 'automation_workflows.name LIKE ?') . ') as matching',
                $like === null ? [] : [$like],
            )
            ->groupBy('automation_workflows.status')
            ->get()
            ->keyBy('status');

        $counts = [];
        $matching = [];

        foreach (WorkflowStatus::cases() as $status) {
            $counts[$status->value] = (int) ($rows[$status->value]->aggregate ?? 0);
            $matching[$status->value] = (int) ($rows[$status->value]->matching ?? 0);
        }

        $counts['total'] = array_sum($counts);

        return [$counts, $matching];
    }

    /** The `?status=` filter, only when it names a real lifecycle state. */
    private function requestedFilter(): ?WorkflowStatus
    {
        return WorkflowStatus::tryFrom((string) request()->query('status', ''));
    }

    /**
     * How many things stop each never-published draft from publishing, from the same
     * WorkflowCompiler::validate() that publish and the builder use — never
     * recalculated in the view. One read for the page's drafts, one catalog for all.
     *
     * @param array<int, AutomationWorkflow> $workflows
     * @return array<int, int> workflow id => issue count (only where it is above zero)
     */
    private function publishIssueCounts(\App\Models\Business $business, array $workflows): array
    {
        $draftIds = [];

        foreach ($workflows as $workflow) {
            if ($workflow->status === WorkflowStatus::Draft) {
                $draftIds[] = (int) $workflow->id;
            }
        }

        if ($draftIds === []) {
            return [];
        }

        $catalog = $this->catalogs->forBusiness($business);
        $issues = [];

        AutomationWorkflowVersion::query()
            ->whereIn('workflow_id', $draftIds)
            ->where('state', \App\Enums\Automation\Workflow\WorkflowVersionState::Draft->value)
            ->get()
            ->each(function (AutomationWorkflowVersion $draft) use ($catalog, &$issues): void {
                $count = array_sum(array_map('count', $this->compiler->validate($draft, $catalog)));

                if ($count > 0) {
                    $issues[(int) $draft->workflow_id] = $count;
                }
            });

        return $issues;
    }

    /**
     * @param bool|null $hasDraft already known for a whole page, so a list never
     *                            asks per row; null for a single workflow
     *
     * @return array<string, mixed>
     */
    private function summary(AutomationWorkflow $workflow, ?bool $hasDraft = null): array
    {
        return [
            'uid' => $workflow->uid,
            'name' => $workflow->name,
            'status' => $workflow->status->value,
            'status_label' => $workflow->status->label(),
            'has_published_version' => $workflow->published_version_id !== null,
            // Null = the whole business (or not selected by this query); otherwise the
            // Location's name, or the selected Locations' names joined.
            'scope_location_name' => $workflow->getAttribute('scope_location_name'),
            'has_draft' => $hasDraft ?? $workflow->draftVersion() !== null,
            'archived_at' => $workflow->archived_at?->toIso8601String(),
            'updated_at' => $workflow->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function versionRules(?AutomationWorkflowVersion $version): ?array
    {
        if ($version === null) {
            return null;
        }

        return [
            'uid' => $version->uid,
            'version_number' => (int) $version->version_number,
            'state' => $version->state->value,
            'trigger_type' => $version->trigger_type?->value,
            'enrollment_policy' => $version->enrollment_policy?->value,
            'enrollment_policy_source' => $version->enrollment_policy_source?->value,
            'failure_policy' => $version->failure_policy?->value,
            'business_location_id' => $version->scope()->singleId(),
            'scope_mode' => $version->scope()->mode(),
            'business_location_ids' => $version->scope()->ids(),
            'published_at' => $version->published_at?->toIso8601String(),
        ];
    }
}
