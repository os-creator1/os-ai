<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Http\Controllers\Controller;
use App\Library\Assistant\Agency\AgencyAssistant;
use App\Library\Assistant\Agency\AgencyMessageRouter;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\ViewAs\ViewAsManager;
use App\Models\GroveAgencyProposal;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Grove across an agency's clients. Off unless GROVE_API_ENABLED; never available while viewing as someone else. */
class AgencyGroveController extends Controller
{
    public function __construct(
        private readonly AgencyAssistant $assistant,
        private readonly AgencyMessageRouter $router,
    ) {
    }

    public function operations(string $workspaceUid): JsonResponse
    {
        [$agency, $actor] = $this->scope($workspaceUid);

        return response()->json(['operations' => $this->assistant->describe($agency, $actor)]);
    }

    public function message(Request $request, string $workspaceUid): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:1000'], 'client_message_id' => ['required', 'uuid']]);
        [$agency, $actor] = $this->scope($workspaceUid);
        $operations = $this->assistant->operations($agency, $actor);
        $route = $this->router->route($agency, $actor, $data['q'], $operations, $data['client_message_id']);

        if ($route['action'] === null) {
            return response()->json(['kind' => 'unsupported', 'message' => $route['reply'], 'operations' => array_keys($operations)]);
        }

        return $this->attempt(function () use ($agency, $actor, $operations, $route, $data) {
            if (! $operations[$route['action']]->writes()) {
                return response()->json(['kind' => 'answer'] + $this->assistant->read($agency, $actor, $route['action'], $route['args']));
            }

            return response()->json(['kind' => 'preview', 'proposal' => $this->view($this->assistant->prepare($agency, $actor, $route['action'], $route['args'], $data['client_message_id']))]);
        });
    }

    public function read(Request $request, string $workspaceUid, string $operation): JsonResponse
    {
        [$agency, $actor] = $this->scope($workspaceUid);

        return $this->attempt(fn () => response()->json($this->assistant->read($agency, $actor, $operation, $request->input('args', []))));
    }

    public function prepare(Request $request, string $workspaceUid): JsonResponse
    {
        $data = $request->validate(['operation' => ['required', 'string', 'max:48'], 'args' => ['sometimes', 'array'], 'client_request_id' => ['required', 'uuid']]);
        [$agency, $actor] = $this->scope($workspaceUid);

        return $this->attempt(fn () => response()->json(['proposal' => $this->view($this->assistant->prepare($agency, $actor, $data['operation'], $data['args'] ?? [], $data['client_request_id']))], 201));
    }

    public function show(string $workspaceUid, string $actionUid): JsonResponse
    {
        [$agency, $actor] = $this->scope($workspaceUid);

        return $this->attempt(fn () => response()->json(['proposal' => $this->view($this->assistant->find($agency, $actor, $actionUid))]));
    }

    public function confirm(Request $request, string $workspaceUid, string $actionUid): JsonResponse
    {
        $data = $request->validate(['confirmation_token' => ['required', 'string', 'max:128']]);
        [$agency, $actor] = $this->scope($workspaceUid);

        return $this->attempt(fn () => response()->json(['proposal' => $this->view($this->assistant->confirm($agency, $actor, $actionUid, $data['confirmation_token']))]));
    }

    public function cancel(string $workspaceUid, string $actionUid): JsonResponse
    {
        [$agency, $actor] = $this->scope($workspaceUid);

        return $this->attempt(fn () => response()->json(['proposal' => $this->view($this->assistant->cancel($agency, $actor, $actionUid))]));
    }

    /** @return array{0: Workspace, 1: User} 404 for anyone without authority over this agency, so nothing is disclosed */
    private function scope(string $workspaceUid): array
    {
        abort_unless(config('grove.api_enabled'), 404);
        $actor = Auth::user();
        $agency = Workspace::query()->where('uid', $workspaceUid)->first();
        abort_if($agency === null || app(ViewAsManager::class)->current($actor) !== null || ! $this->assistant->authorized($agency, $actor), 404);

        return [$agency, $actor];
    }

    private function attempt(callable $work): JsonResponse
    {
        try {
            return $work();
        } catch (AssistantActionRefused $e) {
            return response()->json(['error' => ['code' => $e->reason, 'message' => $e->getMessage()]], $e->reason === 'not_found' ? 404 : 422);
        } catch (ValidationException $e) {
            return response()->json(['error' => ['code' => 'missing_information', 'message' => implode(' ', collect($e->errors())->flatten()->all())]], 422);
        }
    }

    /** @return array<string, mixed> */
    private function view(GroveAgencyProposal $p): array
    {
        return [
            'uid' => $p->uid,
            'operation' => $p->operation,
            'status' => $p->status,
            'preview' => $p->preview,
            'results' => array_map(fn (array $r): array => array_diff_key($r, ['business_id' => 1]), $p->results ?? []),
            'expiresAt' => $p->expires_at->toIso8601String(),
            'canConfirm' => $p->status === 'pending' && $p->expires_at->isFuture(),
            'confirmation_token' => $p->status === 'pending' || $p->status === 'running' ? $this->assistant->token($p) : null,
        ];
    }
}
