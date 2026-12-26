<?php

namespace App\Http\Controllers\Customer\Business;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Library\Ai\AiAllowanceReader;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantActionService;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantContextFactory;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\AssistantPresenter;
use App\Library\Assistant\AssistantProposals;
use App\Library\Assistant\AssistantService;
use App\Library\Assistant\AssistantToolRegistry;
use App\Library\Assistant\AssistantTurn;
use App\Library\Assistant\Capability\ReversibleAction;
use App\Library\Assistant\ConfirmationBinding;
use App\Library\Assistant\Files\AssistantFileStore;
use App\Library\Assistant\Files\ColumnMapper;
use App\Library\Assistant\Insights\InsightProvider;
use App\Library\Assistant\Memory\BusinessMemory;
use App\Library\Assistant\Plans\ActionPlanner;
use App\Models\AssistantActionProposal;
use App\Models\AssistantMemory;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The Grove AI API (contract §4-§8). Every request re-derives Workspace, Business and actor from the authenticated
 * route, and every record is looked up by uid AND that triple. It adds no authority of its own: actions go through the
 * same registry, proposals and execution protocol as the Home assistant, and every write is confirmed.
 */
class GroveController extends Controller
{
    use ResolvesBusinessTenancy;

    public function __construct(
        private readonly AssistantContextFactory $contexts,
        private readonly AssistantService $assistant,
        private readonly AssistantActionService $actions,
        private readonly AssistantPresenter $presenter,
        private readonly AssistantProposals $proposals,
        private readonly AssistantToolRegistry $tools,
        private readonly AiAllowanceReader $allowance,
        private readonly ActionPlanner $planner,
        private readonly BusinessMemory $memory,
        private readonly AssistantFileStore $files,
    ) {
    }

    public function capabilities(string $workspaceUid, string $businessUid): JsonResponse
    {
        $context = $this->context($workspaceUid, $businessUid);

        return response()->json(['capabilities' => $this->tools->describe($context), 'read_only' => $context->viewingAsClient()]);
    }

    /** Run one read capability directly, with no model. */
    public function read(Request $request, string $workspaceUid, string $businessUid, string $tool): JsonResponse
    {
        $context = $this->context($workspaceUid, $businessUid);
        $reader = $this->tools->read($tool);
        abort_if($reader === null || ! $this->tools->offers($context, $tool), 404);
        $args = $this->tools->validate($reader->rules(), $request->input('args', []));

        try {
            $result = $reader->read($context, $args);
        } catch (AssistantActionRefused $e) {
            return $this->refusal($e);
        } catch (AssistantMissingInformation $e) {
            return response()->json(['error' => ['code' => 'missing_information', 'message' => implode(' ', $e->questions), 'options' => $e->options, 'retryable' => true]], 422);
        }

        return response()->json(['tool' => $tool, 'available' => $result->available, 'data' => $result->data, 'facts' => $result->facts, 'links' => $result->links, 'limitations' => $result->limitations, 'blocks' => $result->blocks]);
    }

    public function conversations(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $request->validate(['after' => ['nullable', 'string', 'max:200']]);

        return response()->json($this->assistant->history($this->context($workspaceUid, $businessUid), $request->query('after')));
    }

    public function conversation(Request $request, string $workspaceUid, string $businessUid, string $conversationUid): JsonResponse
    {
        $request->validate(['before' => ['nullable', 'uuid']]);
        $context = $this->context($workspaceUid, $businessUid);
        $conversation = $this->assistant->find($context, $conversationUid) ?? abort(404);
        $view = $this->presenter->conversation($context, $conversation, (int) config('assistant.message_page_size'), $request->query('before'));

        return response()->json($this->withTokens($context, $view));
    }

    /** One conversation (`?conversation=`, default the latest), or an empty state with the AI-data notice. */
    public function current(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $request->validate(['conversation' => ['nullable', 'string', 'max:64'], 'before' => ['nullable', 'uuid']]);
        $context = $this->context($workspaceUid, $businessUid);
        $uid = (string) $request->query('conversation');
        $conversation = $uid !== '' ? ($this->assistant->find($context, $uid) ?? abort(404)) : $this->assistant->latest($context);

        if ($conversation === null) {
            return response()->json([
                'uid' => null,
                'notice' => ['title' => __('ask_ai.data_notice.title'), 'body' => $this->assistant->noticeText()],
                'messages' => [],
                'allowance' => $this->presenter->allowanceView($context, $this->allowance->forWorkspace($context->workspace, $context->business)),
            ]);
        }

        $view = $this->presenter->conversation($context, $conversation, (int) config('assistant.message_page_size'), $request->query('before'));

        return response()->json($this->withTokens($context, $view));
    }

    public function message(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:' . (int) config('assistant.question_max_chars')],
            'client_message_id' => ['required', 'uuid'],
            'conversation' => ['nullable', 'string', 'max:64'],
            'new' => ['sometimes', 'boolean'],
        ]);
        $context = $this->context($workspaceUid, $businessUid);
        $result = $this->assistant->send($context, $data['conversation'] ?? null, $data['q'], $data['client_message_id'], (bool) ($data['new'] ?? false));

        return response()->json($this->withTokens($context, $result), ($result['status'] ?? '') === 'busy' ? 409 : 200);
    }

    public function deleteConversation(string $workspaceUid, string $businessUid, string $conversationUid): JsonResponse
    {
        $context = $this->writable($workspaceUid, $businessUid);
        $deleted = $this->assistant->delete($context, $conversationUid);

        return response()->json(['deleted' => $deleted], $deleted ? 200 : 409);
    }

    /** Prepare an action without a model: the buttons and forms of a surface use this. Nothing executes. */
    public function prepare(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $data = $request->validate([
            'tool' => ['required', 'string', 'max:48'],
            'args' => ['sometimes', 'array'],
            'client_request_id' => ['required', 'uuid'],
        ]);

        return $this->prepareFor($this->writable($workspaceUid, $businessUid), $data['tool'], $data['args'] ?? [], $data['client_request_id']);
    }

    public function show(string $workspaceUid, string $businessUid, string $actionUid): JsonResponse
    {
        $context = $this->context($workspaceUid, $businessUid);

        return response()->json(['proposal' => $this->action($context, $this->actions->find($context, $actionUid) ?? abort(404))]);
    }

    public function confirm(Request $request, string $workspaceUid, string $businessUid, string $actionUid): JsonResponse
    {
        $data = $request->validate(['confirmation_token' => ['required', 'string', 'size:64'], 'password' => ['nullable', 'string', 'max:200']]);
        $context = $this->writable($workspaceUid, $businessUid);
        $proposal = $this->actions->find($context, $actionUid) ?? abort(404);

        if (! hash_equals(ConfirmationBinding::token($proposal), $data['confirmation_token'])) {
            return response()->json(['state' => 'token_mismatch', 'error' => ['code' => 'token_mismatch', 'message' => 'The confirmation does not match what was shown. Reload the preview.', 'retryable' => false]], 409);
        }

        $result = $this->actions->approve($context, $actionUid, $data['password'] ?? null);
        $next = $this->assistant->recordOutcome($context, $result);

        return $this->outcome($context, $result, $next);
    }

    public function cancel(string $workspaceUid, string $businessUid, string $actionUid): JsonResponse
    {
        $context = $this->writable($workspaceUid, $businessUid);
        $result = $this->actions->decline($context, $actionUid);
        $next = $this->assistant->recordOutcome($context, $result);

        return $this->outcome($context, $result, $next);
    }

    /** Undo is a new action: previewed and confirmed like any other. */
    public function undo(Request $request, string $workspaceUid, string $businessUid, string $actionUid): JsonResponse
    {
        $data = $request->validate(['client_request_id' => ['sometimes', 'uuid']]);
        $context = $this->writable($workspaceUid, $businessUid);
        $proposal = $this->actions->find($context, $actionUid) ?? abort(404);
        $tool = $this->tools->action($proposal->tool_key);
        $inverse = $proposal->status === AssistantActionProposal::COMPLETED && $tool instanceof ReversibleAction && $tool->available($context)
            ? $tool->inverse($context, (array) $proposal->params, (array) ($proposal->result['details'] ?? []))
            : null;

        if ($inverse === null) {
            return response()->json(['error' => ['code' => 'not_reversible', 'message' => 'That action cannot be undone from here.', 'retryable' => false]], 422);
        }

        // Without a request id, one action has one undo proposal.
        return $this->prepareFor($context, $inverse[0], $inverse[1], $data['client_request_id'] ?? 'undo:' . $proposal->uid);
    }

    public function plan(string $workspaceUid, string $businessUid, string $planUid): JsonResponse
    {
        $context = $this->context($workspaceUid, $businessUid);

        return response()->json(['plan' => $this->planner->view($this->planner->find($context, $planUid) ?? abort(404))]);
    }

    /** Re-prepare the current step after an interruption or an expired preview. */
    public function resumePlan(string $workspaceUid, string $businessUid, string $planUid): JsonResponse
    {
        $context = $this->writable($workspaceUid, $businessUid);
        $plan = $this->planner->find($context, $planUid) ?? abort(404);
        $conversation = $plan->conversation_id === null ? null : \App\Models\AssistantConversation::query()->find($plan->conversation_id);
        $turn = $this->planner->prepareCurrent($context, $plan, $conversation, null);

        return response()->json(['plan' => $this->planner->view($plan->refresh()), 'proposal' => $turn->proposal === null ? null : $this->action($context, $turn->proposal), 'message' => $turn->body]);
    }

    public function cancelPlan(string $workspaceUid, string $businessUid, string $planUid): JsonResponse
    {
        $context = $this->writable($workspaceUid, $businessUid);
        $plan = $this->planner->find($context, $planUid) ?? abort(404);
        $uid = $plan->steps[$plan->current_step]['proposal_uid'] ?? null;

        // A failed step may still be retried, so cancelling the plan has to decline it too.
        if ($uid !== null && in_array($this->actions->find($context, $uid)?->status, [AssistantActionProposal::PENDING, AssistantActionProposal::FAILED], true)) {
            $this->actions->decline($context, $uid);
        }

        $this->planner->cancel($plan->refresh());

        return response()->json(['plan' => $this->planner->view($plan->refresh())]);
    }

    public function upload(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $context = $this->writable($workspaceUid, $businessUid);
        abort_unless($context->can('create_contact'), 403);
        $request->validate(['file' => ['required', 'file']]);

        try {
            $file = $this->files->put($context, $request->file('file'));
        } catch (AssistantActionRefused $e) {
            return $this->refusal($e);
        }

        $suggested = [];

        foreach (ColumnMapper::map($file->headers) as $field => $column) {
            $suggested[$file->headers[$column]] = $field;
        }

        return response()->json(['uid' => $file->uid, 'name' => $file->original_name, 'rows' => $file->row_count, 'columns' => $file->headers, 'suggested_mapping' => (object) $suggested, 'expires_at' => $file->expires_at->toIso8601String()], 201);
    }

    public function memories(string $workspaceUid, string $businessUid): JsonResponse
    {
        $context = $this->memoryContext($workspaceUid, $businessUid, false);

        return response()->json(['memories' => $this->memory->visible($context)->map(fn (AssistantMemory $m): array => $this->memoryView($m))->values()]);
    }

    public function storeMemory(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $data = $request->validate(['content' => ['required', 'string', 'max:480'], 'personal' => ['sometimes', 'boolean']]);
        $context = $this->memoryContext($workspaceUid, $businessUid, true);
        $this->requireActiveMemory($context);

        try {
            $memory = $this->memory->add($context, $data['content'], (bool) ($data['personal'] ?? false), 'manual');
        } catch (AssistantActionRefused $e) {
            return $this->refusal($e);
        }

        return response()->json($this->memoryView($memory), 201);
    }

    public function updateMemory(Request $request, string $workspaceUid, string $businessUid, string $memoryUid): JsonResponse
    {
        $data = $request->validate(['content' => ['required', 'string', 'max:480']]);
        $context = $this->memoryContext($workspaceUid, $businessUid, true);
        $this->requireActiveMemory($context);
        $memory = $this->memory->find($context, $memoryUid) ?? abort(404);

        try {
            return response()->json($this->memoryView($this->memory->update($memory, $data['content'])));
        } catch (AssistantActionRefused $e) {
            return $this->refusal($e);
        }
    }

    public function destroyMemory(string $workspaceUid, string $businessUid, string $memoryUid): JsonResponse
    {
        $context = $this->memoryContext($workspaceUid, $businessUid, true);
        ($this->memory->find($context, $memoryUid) ?? abort(404))->delete();

        return response()->json(['deleted' => true]);
    }

    public function recommendations(string $workspaceUid, string $businessUid): JsonResponse
    {
        $context = $this->context($workspaceUid, $businessUid);
        $items = [];

        foreach (app()->tagged(InsightProvider::TAG) as $provider) {
            try {
                foreach ($provider->insights($context) as $insight) {
                    $items[] = $insight->toArray();
                }
            } catch (\Throwable $e) {
                // One provider failing never hides the others.
                report($e);
            }
        }

        return response()->json(['recommendations' => array_slice($items, 0, 20)]);
    }

    public function usage(string $workspaceUid, string $businessUid): JsonResponse
    {
        $context = $this->context($workspaceUid, $businessUid);

        return response()->json(['allowance' => $this->presenter->allowanceView($context, $this->allowance->forWorkspace($context->workspace, $context->business))]);
    }

    /** @param array<string, mixed> $args */
    private function prepareFor(AssistantContext $context, string $key, array $args, string $clientRequestId): JsonResponse
    {
        $tool = $this->tools->availableActions($context)[$key] ?? null;
        abort_if($tool === null, 404);
        $idempotency = hash('sha256', 'grove|' . $context->business->id . '|' . $context->user->id . '|' . $clientRequestId);
        $existing = AssistantActionProposal::query()->where('idempotency_key', $idempotency)->first();

        if ($existing !== null) {
            return response()->json(['proposal' => $this->action($context, $existing)]);
        }

        $turn = $this->proposals->prepare($context, null, null, $tool, $args, '', $idempotency);

        if ($turn->proposal === null) {
            return response()->json([
                'error' => [
                    'code' => $turn->kind === AssistantTurn::CLARIFY ? 'missing_information' : 'refused',
                    'message' => $turn->body,
                    'options' => $turn->payload['options'] ?? [],
                    'retryable' => $turn->kind === AssistantTurn::CLARIFY,
                ],
            ], 422);
        }

        return response()->json(['proposal' => $this->action($context, $turn->proposal)], 201);
    }

    /** @return array<string, mixed> */
    private function action(AssistantContext $context, AssistantActionProposal $proposal): array
    {
        $view = $this->presenter->proposal($proposal);
        $tool = $this->tools->action($proposal->tool_key);
        $view['confirmation_token'] = $view['canConfirm'] ? ConfirmationBinding::token($proposal) : null;
        $view['canUndo'] = $proposal->status === AssistantActionProposal::COMPLETED && $tool instanceof ReversibleAction;

        return $view;
    }

    /** @param array<string, mixed> $view */
    private function withTokens(AssistantContext $context, array $view): array
    {
        foreach ($view['messages'] ?? [] as $i => $message) {
            if (($message['proposal'] ?? null) !== null) {
                $proposal = $this->actions->find($context, (string) $message['proposal']['uid']);

                if ($proposal !== null) {
                    $view['messages'][$i]['proposal'] = $this->action($context, $proposal);
                }
            }
        }

        return $view;
    }

    private function outcome(AssistantContext $context, array $result, ?\App\Models\AssistantMessage $next = null): JsonResponse
    {
        $followUp = null;

        if ($next !== null) {
            $proposal = ($next->payload['proposal_uid'] ?? null) === null ? null : $this->actions->find($context, (string) $next->payload['proposal_uid']);
            $view = $this->presenter->message($next, $proposal, $this->allowance->forWorkspace($context->workspace, $context->business));
            $followUp = $this->withTokens($context, ['messages' => [$view]])['messages'][0];
        }

        return response()->json(($followUp === null ? [] : ['follow_up' => $followUp]) + [
            'state' => $result['state'],
            'proposal' => $this->action($context, $result['proposal']),
            'message' => $result['message'],
            'url' => $result['url'],
        ], $result['state'] === 'busy' ? 409 : 200);
    }

    private function refusal(AssistantActionRefused $e): JsonResponse
    {
        return response()->json(['error' => ['code' => $e->reason, 'message' => $e->getMessage(), 'retryable' => false]], 422);
    }

    /** @return array<string, mixed> */
    private function memoryView(AssistantMemory $m): array
    {
        return ['uid' => $m->uid, 'content' => $m->content, 'kind' => $m->kind, 'personal' => $m->user_id !== null, 'source' => $m->source, 'updated_at' => $m->updated_at?->toIso8601String()];
    }

    private function memoryContext(string $workspaceUid, string $businessUid, bool $write): AssistantContext
    {
        abort_unless($this->memory->enabled(), 404);

        return $write ? $this->writable($workspaceUid, $businessUid) : $this->context($workspaceUid, $businessUid);
    }

    /** Listing and deleting stay available when memory is switched off; adding and changing do not. */
    private function requireActiveMemory(AssistantContext $context): void
    {
        abort_unless($this->memory->active($context), 404);
    }

    /** A file this person created here (a contact export), while it lasts. */
    public function download(string $workspaceUid, string $businessUid, string $fileUid): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        // Not gated on the API switch: the Home assistant makes exports too.
        [$workspace, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $context = $this->contexts->make($workspace, $business, Auth::user());
        abort_if($context->viewingAsClient(), 403, 'Not available while viewing as a client.');
        // Permission, module, rollout and emergency stop as they are now, not as they were when the file was made.
        abort_unless(app(\App\Library\Assistant\AssistantToolRegistry::class)->permits($context, 'export_contacts'), 403);
        $file = \App\Models\AssistantFile::query()->where('uid', $fileUid)->where('business_id', $context->business->id)->where('user_id', $context->user->id)
            ->where('expires_at', '>', now())->where('path', 'like', 'assistant-exports/%')->firstOrFail();

        abort_unless(app(\App\Library\Assistant\Tools\Contacts\ExportContactsTool::class)->canDownload($context, $file), 403);

        return \Illuminate\Support\Facades\Storage::disk('local')->download($file->path, $file->original_name);
    }

    /** Nothing is ever changed on a client's behalf while an agency is viewing as them. */
    private function writable(string $workspaceUid, string $businessUid): AssistantContext
    {
        $context = $this->context($workspaceUid, $businessUid);
        abort_if($context->viewingAsClient(), 403, 'Not available while viewing as a client.');

        return $context;
    }

    private function context(string $workspaceUid, string $businessUid): AssistantContext
    {
        abort_unless((bool) config('grove.api_enabled'), 404);
        [$workspace, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);

        /** @var User $user */
        $user = Auth::user();

        return $this->contexts->make($workspace, $business, $user);
    }
}
