<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Crm\CrmContactStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\Contacts\ContactDirectory;
use App\Library\Crm\CrmBoard;
use App\Library\Crm\CrmBoardFilters;
use App\Library\Crm\CrmMoney;
use App\Library\Crm\CrmOpportunityDetail;
use App\Models\CatalogItem;
use App\Models\Contacts;
use App\Library\Crm\CrmOpportunityService;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Library\Crm\Exceptions\CrmStageConflictException;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\CrmOpportunity;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * CRM Opportunities — a Business's sales board, its deals, and each deal's
 * history. (Not the AI COO Advisor, which lives at customer.opportunities.*.)
 *
 * TENANCY. Every request resolves the Workspace/Business pair through the shared
 * ResolvesBusinessTenancy chain, gated on the CRM platform feature, and then looks
 * every pipeline, stage, deal and contact up INSIDE that Business. Anything from
 * another Business is simply not found: the same 404 as an unknown uid.
 *
 * PERMISSIONS reuse the customer's contact permissions — a deal is always about a
 * contact: `view_contact` to see the board, `update_contact` to change anything.
 */
class CrmOpportunitiesController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    public const VIEW_PERMISSION = 'view_contact';

    public const MANAGE_PERMISSION = 'update_contact';

    public function __construct(
        private readonly CrmBoard $board,
        private readonly CrmOpportunityService $opportunities,
        private readonly ContactDirectory $contacts,
    ) {
    }

    public function board(Request $request, string $workspaceUid, string $businessUid): View
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::VIEW_PERMISSION);

        $pipelines = $this->board->pipelines($business);

        if ($pipelines->isEmpty()) {
            return view('customer.crm.setup');
        }

        $pipeline = $pipelines->firstWhere('uid', (string) $request->query('pipeline')) ?? $pipelines->first();
        $filters = CrmBoardFilters::fromRequest($request);

        $tagFilter = $filters->tags === [] ? [] : app(\App\Library\Crm\TagManager::class)->tagsForBusiness($business, true)
            ->whereIn('uid', $filters->tags)->values()->map(fn (\App\Models\Tag $tag) => $tag->pickerPayload())->all();

        return view('customer.crm.board', [
            'tagFilter' => $tagFilter,
            'pipelines' => $pipelines,
            'pipeline' => $pipeline,
            'filters' => $filters,
            'board' => $this->board->board($business, $pipeline, $filters, (int) Auth::id()),
        ]);
    }

    public function create(Request $request, string $workspaceUid, string $businessUid): View|RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        $pipelines = $this->board->pipelines($business);

        if ($pipelines->isEmpty()) {
            return redirect()->route('customer.workspaces.businesses.crm.board', [$workspaceUid, $businessUid]);
        }

        $pipeline = $pipelines->firstWhere('uid', (string) $request->query('pipeline', old('pipeline'))) ?? $pipelines->first();
        $contactUid = (string) $request->query('contact', (string) old('contact'));
        $contact = $contactUid !== '' ? $this->contacts->findForBusiness($business, $contactUid, (int) Auth::id()) : null;

        return view('customer.crm.create', [
            'pipelines' => $pipelines,
            'pipeline' => $pipeline,
            'stages' => $pipeline->activeStages()->get(),
            'startingStage' => $this->opportunities->startingStage($pipeline),
            'contact' => $contact === null ? null : ($this->contacts->summaries($business, [(int) $contact->id], (int) Auth::id())[(int) $contact->id] ?? null),
        ]);
    }

    public function store(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:' . CrmOpportunityService::TITLE_MAX],
            'contact' => ['required', 'string', 'max:64'],
            'pipeline' => ['required', 'string', 'max:64'],
            'stage' => ['nullable', 'string', 'max:64'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:' . (CrmMoney::MAX_MINOR / 100)],
        ], [
            'contact.required' => 'Choose the contact this opportunity is with.',
        ]);

        $pipeline = $this->pipeline($business, $data['pipeline']);
        // A Contact at a Location the actor cannot reach is, for them, simply not a
        // contact of this Business: the same answer as an unknown uid.
        $contact = $this->contacts->findForBusiness($business, $data['contact'], (int) Auth::id());

        if ($contact === null) {
            return back()->withInput()->withErrors(['contact' => 'Choose a contact of this Business.']);
        }

        $stage = empty($data['stage']) ? null : $this->stage($pipeline, $data['stage']);

        try {
            $opportunity = $this->opportunities->create($business, $pipeline, $contact, $data['title'], CrmMoney::toMinor($data['value'] ?? null), $stage, (int) Auth::id());
        } catch (CrmRuleException $exception) {
            return back()->withInput()->withErrors(['title' => $exception->getMessage()]);
        }

        return redirect()
            ->route('customer.workspaces.businesses.crm.board', [$workspaceUid, $businessUid, 'pipeline' => $pipeline->uid])
            ->with(['status' => 'success', 'message' => '"' . $opportunity->title . '" added to ' . $pipeline->name . '.']);
    }

    public function show(string $workspaceUid, string $businessUid, string $opportunityUid): View
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::VIEW_PERMISSION);

        $opportunity = $this->opportunity($business, $opportunityUid);
        $pipeline = CrmPipeline::query()->forBusiness($business)->find($opportunity->pipeline_id) ?? abort(404);
        $stage = CrmPipelineStage::query()->where('business_id', $business->id)->find($opportunity->stage_id) ?? abort(404);
        $canManage = Gate::allows(self::MANAGE_PERMISSION);

        return view('customer.crm.show', [
            'opportunity' => $opportunity,
            'pipeline' => $pipeline,
            'stage' => $stage,
            'canManage' => $canManage,
            'detail' => app(CrmOpportunityDetail::class)->build($business, $workspaceUid, $businessUid, $opportunity, $pipeline, $stage, $canManage),
        ]);
    }

    /**
     * Package choices for the detail page's picker, searched by name. Business-scoped; the deal's current
     * package is always included so the picker never loses what is assigned, however many packages exist.
     */
    public function packages(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $term = trim((string) ($validated['q'] ?? ''));

        $items = CatalogItem::query()
            ->where('business_id', $business->id)
            ->where('type', 'package')
            ->where(function ($q) use ($opportunity, $term): void {
                $q->where(function ($active) use ($term): void {
                    $active->where('lifecycle_state', \App\Enums\Catalog\CatalogItemLifecycleState::Active->value);
                    if ($term !== '') {
                        $active->where('name', 'like', '%' . addcslashes($term, '\\%_') . '%');
                    }
                });
                if ($opportunity->catalog_item_id !== null) {
                    $q->orWhere('id', $opportunity->catalog_item_id);
                }
            })
            ->orderByRaw('id = ? desc', [$opportunity->catalog_item_id ?? 0])
            ->orderBy('position')->orderBy('name')
            ->limit($term === '' ? CrmOpportunityDetail::PACKAGE_PICKER_LIMIT : 50) // a cleared search restores the full initial list
            ->get(['id', 'uid', 'name', 'lifecycle_state']);

        return response()->json(['ok' => true, 'items' => $items->map(fn (CatalogItem $i) => [
            'uid' => (string) $i->uid,
            'name' => $i->name . ($i->isArchived() ? ' (archived)' : ''),
            'selected' => (int) $i->id === (int) $opportunity->catalog_item_id,
        ])->values()]);
    }

    /**
     * One inline detail edit from the "saves as you go" card. JSON in, JSON out: the
     * answer carries the canonical stored value so the page shows what was really saved.
     * Authorization, tenancy and every validation are re-done here, never trusted from the page.
     */
    public function field(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);

        $data = $request->validate([
            'field' => ['required', Rule::in(['title', 'value', 'event_date', 'package', 'owner', 'contact_status'])],
            'value' => ['nullable', 'string', 'max:200'],
        ]);
        $value = isset($data['value']) ? trim($data['value']) : null;
        $value = $value === '' ? null : $value;
        $actor = (int) Auth::id();
        $change = null;

        try {
            if ($data['field'] !== 'title' && ! $opportunity->isOpen()) {
                throw new CrmRuleException('This opportunity is already ' . strtolower($opportunity->status->label()) . '. Reopen it to edit its details.');
            }

            switch ($data['field']) {
                case 'title':
                    $this->opportunities->rename($opportunity, (string) $value);
                    break;
                case 'value':
                    if ($value !== null && ! preg_match('/^\d{1,3}(,?\d{3})*(\.\d{1,2})?$|^\d+(\.\d{1,2})?$/', $value)) {
                        throw new CrmRuleException('Enter a number like 1500 or 1500.50.');
                    }
                    // Bound the integer part before the float conversion in toMinor() can overflow.
                    if ($value !== null && strlen(ltrim(str_replace(',', '', explode('.', $value)[0]), '0')) > 12) {
                        throw new CrmRuleException('Enter a value between 0 and ' . number_format(CrmMoney::MAX_MINOR / 100, 2) . '.');
                    }
                    $change = $this->opportunities->setValue($opportunity, CrmMoney::toMinor($value), $actor);
                    break;
                case 'event_date':
                    $change = $this->opportunities->setEventDate($opportunity, $value, $actor);
                    break;
                case 'package':
                    $item = $value === null ? null : (CatalogItem::query()->where('business_id', $business->id)->where('type', 'package')->where('uid', $value)->first() ?? abort(404));
                    $change = $this->opportunities->setPackage($opportunity, $item, $actor);
                    break;
                case 'owner':
                    $user = $value === null ? null : (User::query()->where('uid', $value)->first() ?? abort(404));
                    $change = $this->opportunities->setOwner($opportunity, $user?->id, $actor);
                    break;
                case 'contact_status':
                    $status = CrmContactStatus::tryFrom((string) $value) ?? throw new CrmRuleException('Choose a contact status.');
                    $this->opportunities->setContactStatus($opportunity, $status, actorUserId: $actor, requireOpen: true);
                    break;
            }
        } catch (CrmRuleException $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 422);
        }

        $opportunity->refresh();
        $detail = ['ok' => true, 'field' => $data['field']];

        if ($data['field'] === 'contact_status') {
            $detail['activity'] = $this->latestActivityHtml($opportunity);
        } elseif ($change !== null) {
            $change->load('actor:id,first_name,last_name');
            $detail['activity'] = view('customer.crm.opportunity._event', ['entry' => CrmOpportunityDetail::fieldChangeEntry($change)])->render();
        }

        return response()->json($detail + [
            'value' => CrmMoney::toInput($opportunity->value_minor),
            'title' => $opportunity->title,
            'event_date' => $opportunity->event_date?->format('Y-m-d'),
            'event_date_label' => $opportunity->event_date?->format('D, M j, Y'),
            'contact_status' => $opportunity->contact_status->value,
        ]);
    }

    /** Adds a note to the deal. A repeated `token` answers with the note already saved. */
    public function note(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:' . \App\Models\CrmOpportunityNote::BODY_MAX],
            'token' => ['nullable', 'uuid'],
        ]);

        try {
            $note = $this->opportunities->addNote($opportunity, $data['body'], (int) Auth::id(), $data['token'] ?? null);
        } catch (CrmRuleException $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 422);
        }

        $note->load('author:id,first_name,last_name');

        return response()->json([
            'ok' => true,
            'html' => view('customer.crm.opportunity._event', ['entry' => CrmOpportunityDetail::noteEntry($note)])->render(),
        ]);
    }

    private function latestActivityHtml(CrmOpportunity $opportunity): ?string
    {
        $history = $opportunity->history()->with('actor:id,first_name,last_name')->first();

        if ($history === null) {
            return null;
        }

        return view('customer.crm.opportunity._event', ['entry' => app(CrmOpportunityDetail::class)->historyEntry($history)])->render();
    }

    public function update(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:' . CrmOpportunityService::TITLE_MAX],
            'value' => ['nullable', 'numeric', 'min:0', 'max:' . (CrmMoney::MAX_MINOR / 100)],
        ]);

        return $this->attempt(fn () => $this->opportunities->updateDetails($opportunity, $data['title'], CrmMoney::toMinor($data['value'] ?? null)), 'Saved.');
    }

    /**
     * Move to another stage: from the board's drag and drop (JSON) or the
     * detail page's form (redirect back). Same validation, same service.
     */
    public function move(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse|RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);

        $data = $request->validate([
            'stage' => ['required', 'string', 'max:64'],
            'from_stage' => ['nullable', 'string', 'max:64'],
        ]);
        $pipeline = CrmPipeline::query()->forBusiness($business)->find($opportunity->pipeline_id) ?? abort(404);
        $stage = $this->stage($pipeline, $data['stage']);
        // The stage the board last saw the card in. Looked up inside the same
        // pipeline, so a forged uid is the same 404 as a forged target.
        $expectedFrom = empty($data['from_stage']) ? null : $this->stage($pipeline, $data['from_stage']);

        try {
            $moved = $this->opportunities->moveToStage($opportunity, $stage, (int) Auth::id(), $expectedFrom);
        } catch (CrmStageConflictException $exception) {
            if (! $request->expectsJson()) {
                return back()->with(['status' => 'error', 'message' => $exception->getMessage()]);
            }

            $current = CrmPipelineStage::query()->where('pipeline_id', $pipeline->id)->find($exception->currentStageId);

            return response()->json([
                'ok' => false,
                'code' => 'stage_conflict',
                'message' => $exception->getMessage(),
                'opportunity_uid' => (string) $opportunity->uid,
                'stage_uid' => $current?->uid,
            ], 409);
        } catch (CrmRuleException $exception) {
            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => $exception->getMessage()], 422)
                : back()->with(['status' => 'error', 'message' => $exception->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json($this->moveReceipt($business, $pipeline, $opportunity, $stage, $expectedFrom, $moved, CrmBoardFilters::fromRequest($request)));
        }

        return back()->with(['status' => 'success', 'message' => $moved ? 'Moved to ' . $stage->name . '.' : 'Already in ' . $stage->name . '.']);
    }

    /**
     * The compact answer to a board move: no HTML, just the confirmed stage and
     * the canonical header totals (under the board's own filters, passed on the
     * query string) of the two columns involved, so the browser can correct two
     * numbers instead of re-rendering a board.
     *
     * @return array<string, mixed>
     */
    private function moveReceipt(Business $business, CrmPipeline $pipeline, CrmOpportunity $opportunity, CrmPipelineStage $to, ?CrmPipelineStage $from, bool $moved, CrmBoardFilters $filters): array
    {
        $stageIds = array_values(array_unique(array_filter([(int) $to->id, $from === null ? null : (int) $from->id])));
        $totals = $this->board->stageTotals($business, $pipeline, $filters, $stageIds, (int) Auth::id());
        $stages = CrmPipelineStage::query()->whereIn('id', $stageIds)->get()->keyBy('id');

        $describe = fn (CrmPipelineStage $stage): array => [
            'stage_uid' => (string) $stage->uid,
            'count' => $totals[$stage->id]['count'],
            'value_minor' => $totals[$stage->id]['value_minor'],
            'label' => CrmBoard::totalLabel($totals[$stage->id]['count'], $totals[$stage->id]['value_minor'], $business->currency_code),
        ];

        return [
            'ok' => true,
            'moved' => $moved,
            'opportunity_uid' => (string) $opportunity->uid,
            'stage_uid' => (string) $to->uid,
            'stage' => ['uid' => (string) $to->uid, 'name' => $to->name],
            'duration' => CrmOpportunityDetail::duration($opportunity->stage_entered_at),
            'activity' => $moved ? $this->latestActivityHtml($opportunity) : null,
            'source_totals' => $from !== null && ! $from->is($to) ? $describe($stages[$from->id]) : null,
            'target_totals' => $describe($stages[$to->id]),
        ];
    }

    public function won(string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);

        return $this->attempt(fn () => $this->opportunities->markWon($opportunity, (int) Auth::id()), 'Marked as won.');
    }

    public function lost(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);

        $data = $request->validate(['lost_reason' => ['nullable', 'string', 'max:255']]);

        return $this->attempt(fn () => $this->opportunities->markLost($opportunity, $data['lost_reason'] ?? null, (int) Auth::id()), 'Marked as lost.');
    }

    public function reopen(string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);

        return $this->attempt(fn () => $this->opportunities->reopen($opportunity, (int) Auth::id()), 'Reopened.');
    }

    public function contactStatus(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $opportunity = $this->opportunity($business, $opportunityUid);

        $data = $request->validate(['contact_status' => ['required', Rule::enum(CrmContactStatus::class)]]);
        $status = CrmContactStatus::from($data['contact_status']);

        return $this->attempt(fn () => $this->opportunities->setContactStatus($opportunity, $status, actorUserId: (int) Auth::id()), 'Contact status: ' . $status->label() . '.');
    }

    /** The "Add opportunity" contact picker: this Business's contacts only. */
    public function contactSearch(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        return response()->json([
            'results' => array_map(fn (array $contact) => [
                'id' => $contact['uid'],
                'text' => $contact['name'] !== null ? $contact['name'] . ' · ' . $contact['phone'] : $contact['phone'],
            ], $this->contacts->search($business, $search, 20, (int) Auth::id())),
        ]);
    }

    private function business(string $workspaceUid, string $businessUid): Business
    {
        [, $business] = $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::Crm->value);

        return $business;
    }

    /**
     * Implementation Contract 08B — Location ACL. A deal with a proven
     * `location_id` is additionally re-checked against LocationAccessGuard,
     * re-derived from persistence, never a route-supplied value. A NULL
     * `location_id` is never guessed and never gates access on its own —
     * the actor's own Business-level access, already confirmed by
     * business(), governs exactly as it did before this contract. A denial
     * folds into the same 404 every other tenancy failure in this
     * controller already uses.
     */
    private function opportunity(Business $business, string $uid): CrmOpportunity
    {
        $opportunity = CrmOpportunity::query()->where('business_id', $business->id)->where('uid', $uid)->first() ?? abort(404);

        if ($opportunity->location_id !== null) {
            $location = $opportunity->location;

            if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation((int) Auth::id(), $location)) {
                abort(404);
            }
        }

        return $opportunity;
    }

    private function pipeline(Business $business, string $uid): CrmPipeline
    {
        return CrmPipeline::query()->forBusiness($business)->active()->where('uid', $uid)->first() ?? abort(404);
    }

    private function stage(CrmPipeline $pipeline, string $uid): CrmPipelineStage
    {
        return CrmPipelineStage::query()
            ->where('business_id', $pipeline->business_id)
            ->where('pipeline_id', $pipeline->id)
            ->where('uid', $uid)
            ->first() ?? abort(404);
    }

    private function attempt(callable $change, string $success): RedirectResponse
    {
        try {
            $change();
        } catch (CrmRuleException $exception) {
            return back()->with(['status' => 'error', 'message' => $exception->getMessage()]);
        }

        return back()->with(['status' => 'success', 'message' => $success]);
    }
}
