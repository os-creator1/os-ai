<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Contacts\ContactDirectory;
use App\Library\Crm\CrmBoard;
use App\Library\Crm\CrmBoardFilters;
use App\Library\Crm\CrmMoney;
use App\Library\Crm\CrmOpportunityService;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Library\Crm\Exceptions\CrmStageConflictException;
use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\CrmOpportunity;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The phone's CRM pipeline: the same board, deal rules and history as the web CrmOpportunitiesController, through the same services
 * (CrmBoard, CrmOpportunityService), permissions (view_contact to read, update_contact to change) and Location ACL. Nothing here has its own
 * rules; a refusal from the service is relayed as a 422 with the service's own words. Every access miss is the uniform 404.
 */
class MobileOpportunityController extends MobileController
{
    public function __construct(
        private readonly CrmBoard $board,
        private readonly CrmOpportunityService $deals,
        private readonly ContactDirectory $contacts,
    ) {
    }

    /** Pipelines with their active stages (the pickers on the new-deal form and the board's pipeline switcher). */
    public function pipelines(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid, 'view_contact');

        if ($business === null) {
            return $this->notFound();
        }

        return $this->ok($this->board->pipelines($business)->map(fn (CrmPipeline $p) => [
            'uid' => (string) $p->uid,
            'name' => $p->name,
            'stages' => $p->activeStages()->get()->map(fn (CrmPipelineStage $s) => ['uid' => (string) $s->uid, 'name' => $s->name])->values(),
        ])->values());
    }

    /** One pipeline's board: columns (stage, totals, newest cards). status=open|won|lost|all, q=search. */
    public function index(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid, 'view_contact');

        if ($business === null) {
            return $this->notFound();
        }

        $pipelines = $this->board->pipelines($business);
        $pipeline = $pipelines->firstWhere('uid', (string) $request->query('pipeline', '')) ?? $pipelines->first();

        if ($pipeline === null) {
            return $this->ok(['pipeline' => null, 'columns' => [], 'total' => 0, 'currency' => $business->currency_code]);
        }

        $board = $this->board->board($business, $pipeline, CrmBoardFilters::fromRequest($request), (int) $this->actor($request)->id);

        return $this->ok([
            'pipeline' => ['uid' => (string) $pipeline->uid, 'name' => $pipeline->name],
            'currency' => $board['currency'],
            'total' => $board['total'],
            'columns' => array_map(fn (array $c) => [
                'key' => $c['key'],
                'name' => $c['name'],
                'count' => $c['count'],
                'label' => CrmBoard::totalLabel($c['count'], $c['value_minor'], $board['currency']),
                'cards' => array_map(fn (array $card) => $this->card($card), $c['cards']),
            ], $board['columns']),
        ]);
    }

    public function show(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid, 'view_contact');
        $deal = $business === null ? null : $this->deal($request, $business, $opportunityUid);

        return $deal === null ? $this->notFound() : $this->ok($this->present($request, $business, $deal, true));
    }

    public function store(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid, 'update_contact');

        if ($business === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->all(), [
            'title' => ['required', 'string', 'max:' . CrmOpportunityService::TITLE_MAX],
            'contact_uid' => ['required', 'string', 'max:64'],
            'pipeline_uid' => ['required', 'string', 'max:64'],
            'stage_uid' => ['nullable', 'string', 'max:64'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:' . (CrmMoney::MAX_MINOR / 100)],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', (string) $v->errors()->first(), 422);
        }

        $pipeline = CrmPipeline::query()->forBusiness($business)->active()->where('uid', $request->input('pipeline_uid'))->first();
        $contact = $this->contacts->findForBusiness($business, (string) $request->input('contact_uid'), (int) $this->actor($request)->id);
        $stage = $pipeline === null || ! $request->filled('stage_uid') ? null : $this->stage($pipeline, (string) $request->input('stage_uid'));

        if ($pipeline === null || $contact === null || ($request->filled('stage_uid') && $stage === null)) {
            return $this->notFound();
        }

        try {
            $deal = $this->deals->create($business, $pipeline, $contact, (string) $request->input('title'), CrmMoney::toMinor($request->input('value')), $stage, (int) $this->actor($request)->id);
        } catch (CrmRuleException $e) {
            return $this->fail('rule_refused', $e->getMessage(), 422);
        }

        return $this->ok($this->present($request, $business, $deal->fresh(), true), 201);
    }

    public function update(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        return $this->change($request, $workspaceUid, $businessUid, $opportunityUid, function (CrmOpportunity $deal) use ($request) {
            $data = Validator::make($request->all(), [
                'title' => ['required', 'string', 'max:' . CrmOpportunityService::TITLE_MAX],
                'value' => ['nullable', 'numeric', 'min:0', 'max:' . (CrmMoney::MAX_MINOR / 100)],
            ])->validate();
            $this->deals->updateDetails($deal, $data['title'], CrmMoney::toMinor($data['value'] ?? null));
        });
    }

    public function move(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid, 'update_contact');
        $deal = $business === null ? null : $this->deal($request, $business, $opportunityUid);

        if ($deal === null) {
            return $this->notFound();
        }

        if (! $request->filled('stage_uid')) {
            return $this->fail('validation_failed', 'Choose a stage.', 422);
        }

        $pipeline = CrmPipeline::query()->forBusiness($business)->find($deal->pipeline_id);
        $to = $pipeline === null ? null : $this->stage($pipeline, (string) $request->input('stage_uid'));
        $from = $pipeline === null || ! $request->filled('from_stage_uid') ? null : $this->stage($pipeline, (string) $request->input('from_stage_uid'));

        if ($to === null || ($request->filled('from_stage_uid') && $from === null)) {
            return $this->notFound();
        }

        try {
            $this->deals->moveToStage($deal, $to, (int) $this->actor($request)->id, $from);
        } catch (CrmStageConflictException $e) {
            return $this->fail('stage_conflict', $e->getMessage(), 409);
        } catch (CrmRuleException $e) {
            return $this->fail('rule_refused', $e->getMessage(), 422);
        }

        return $this->ok($this->present($request, $business, $deal->fresh(), true));
    }

    public function won(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        return $this->change($request, $workspaceUid, $businessUid, $opportunityUid, fn (CrmOpportunity $d) => $this->deals->markWon($d, (int) $this->actor($request)->id));
    }

    public function lost(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        $reason = mb_substr(trim((string) $request->input('reason', '')), 0, 255);

        return $this->change($request, $workspaceUid, $businessUid, $opportunityUid, fn (CrmOpportunity $d) => $this->deals->markLost($d, $reason === '' ? null : $reason, (int) $this->actor($request)->id));
    }

    public function reopen(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): JsonResponse
    {
        return $this->change($request, $workspaceUid, $businessUid, $opportunityUid, fn (CrmOpportunity $d) => $this->deals->reopen($d, (int) $this->actor($request)->id));
    }

    /** Runs a service change on a deal this actor may edit and returns the fresh detail; a rule refusal is the service's own message as a 422. */
    private function change(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid, callable $do): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid, 'update_contact');
        $deal = $business === null ? null : $this->deal($request, $business, $opportunityUid);

        if ($deal === null) {
            return $this->notFound();
        }

        try {
            $do($deal);
        } catch (CrmRuleException $e) {
            return $this->fail('rule_refused', $e->getMessage(), 422);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->fail('validation_failed', (string) collect($e->errors())->flatten()->first(), 422);
        }

        return $this->ok($this->present($request, $business, $deal->fresh(), true));
    }

    private function business(Request $request, string $workspaceUid, string $businessUid, string $permission): ?Business
    {
        return $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CRM, $permission)[1] ?? null;
    }

    /** Same rule as the web controller: inside the Business, and a deal at a proven Location must be at one the actor may reach. */
    private function deal(Request $request, Business $business, string $uid): ?CrmOpportunity
    {
        $deal = CrmOpportunity::query()->where('business_id', $business->id)->where('uid', $uid)->first();

        if ($deal === null) {
            return null;
        }

        if ($deal->location_id !== null) {
            $location = $deal->location;

            if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation((int) $this->actor($request)->id, $location)) {
                return null;
            }
        }

        return $deal;
    }

    private function stage(CrmPipeline $pipeline, string $uid): ?CrmPipelineStage
    {
        return CrmPipelineStage::query()->where('business_id', $pipeline->business_id)->where('pipeline_id', $pipeline->id)->where('uid', $uid)->first();
    }

    /** @param array<string, mixed> $card */
    private function card(array $card): array
    {
        return [
            'uid' => $card['uid'], 'title' => $card['title'], 'value' => $card['value'], 'value_minor' => $card['value_minor'],
            'status' => $this->enum($card['status']), 'contact_status' => $this->enum($card['contact_status']),
            'stage_entered_at' => optional($card['stage_entered_at'])->toIso8601String(), 'contact' => $card['contact'],
        ];
    }

    private function present(Request $request, Business $business, CrmOpportunity $deal, bool $withHistory): array
    {
        $pipeline = CrmPipeline::query()->forBusiness($business)->find($deal->pipeline_id);
        $stage = CrmPipelineStage::query()->where('business_id', $business->id)->find($deal->stage_id);
        $out = [
            'uid' => (string) $deal->uid, 'title' => $deal->title, 'value' => CrmMoney::format($deal->value_minor, $deal->currency_code),
            'value_input' => CrmMoney::toInput($deal->value_minor), 'currency' => $deal->currency_code,
            'status' => $this->enum($deal->status), 'contact_status' => $this->enum($deal->contact_status), 'lost_reason' => $deal->lost_reason,
            'pipeline' => $pipeline === null ? null : ['uid' => (string) $pipeline->uid, 'name' => $pipeline->name],
            'stage' => $stage === null ? null : ['uid' => (string) $stage->uid, 'name' => $stage->name],
            'stages' => $pipeline === null ? [] : $pipeline->activeStages()->get()->map(fn (CrmPipelineStage $s) => ['uid' => (string) $s->uid, 'name' => $s->name])->values(),
            'stage_entered_at' => optional($deal->stage_entered_at)->toIso8601String(), 'created_at' => optional($deal->created_at)->toIso8601String(),
            'contact' => $deal->contact_id === null ? null : ($this->contacts->summaries($business, [(int) $deal->contact_id], (int) $this->actor($request)->id)[(int) $deal->contact_id] ?? null),
        ];

        if ($withHistory) {
            $out['history'] = $deal->history()->with('actor:id,first_name,last_name')->limit(50)->get()->map(fn ($h) => [
                'event' => $h->event, 'from_stage' => $h->from_stage_name, 'to_stage' => $h->to_stage_name,
                'actor' => $h->actor === null ? null : trim($h->actor->first_name . ' ' . $h->actor->last_name),
                'at' => optional($h->created_at)->toIso8601String(),
            ])->values();
        }

        return $out;
    }

    private function enum(mixed $value): ?string
    {
        return $value instanceof \BackedEnum ? $value->value : ($value === null ? null : (string) $value);
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'no-store');
    }
}
