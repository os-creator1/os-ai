<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Library\OwnerApp\Actions\OwnerActionCatalog;
use App\Library\OwnerApp\Ai\OwnerIntentInterpreter;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformOwner\PlatformOwnerAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Preview and confirm for every change the app can make, plus the assistant. */
class OwnerActionController extends Controller
{
    public function __construct(private readonly OwnerActionCatalog $catalog)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => ['actions' => $this->catalog->runner()->discover(), 'ai_available' => $this->interpreter() !== null,
            'presets' => $this->presets()]]);
    }

    /** The configured trial lengths, then the other configured shortcuts. */
    private function presets(): array
    {
        return array_merge(array_map(fn (int $days) => [
            'key' => 'trial_' . $days, 'label' => 'Grant ' . $days . '-day trial', 'action' => 'owner_set_trial', 'args' => ['days' => $days], 'defaults' => [],
        ], (array) config('owner.trial_preset_days')), (array) config('owner.presets'));
    }

    public function preview(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['args' => ['present', 'array']]);

        return response()->json(['data' => $this->catalog->runner()->preview($request->user(), $key, $data['args'])]);
    }

    public function execute(Request $request, string $key): JsonResponse
    {
        $data = $request->validate([
            'args' => ['present', 'array'],
            'fingerprint' => ['required', 'string', 'size:64'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        return response()->json(['data' => $this->catalog->runner()->execute(
            $request->user(), $request->attributes->get('owner_device'), $key, $data['args'], $data['fingerprint'], $data['idempotency_key'],
        )]);
    }

    /** A sentence in; out comes an answer and at most a PREVIEW. Nothing is executed from here. */
    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate([
            'request' => ['required', 'string', 'max:500'],
            'account' => ['nullable', 'uuid'],
            'timezone' => ['nullable', 'timezone'],
        ]);
        $interpreter = $this->interpreter()
            ?? throw new OwnerAppException('ai_unavailable', 'The assistant is not available yet. Use Accounts and Actions.', 409);

        $runner = $this->catalog->runner();
        $answer = $interpreter->interpret($request->user(), $data['request'], $runner->discover(), $data);
        $preview = null;
        $args = (array) ($answer['args'] ?? []);

        if (($answer['action'] ?? null) !== null) {
            $preview = $this->grove() ? $this->propose($request, (string) $answer['action'], $args)
                : $runner->preview($request->user(), (string) $answer['action'], $args);
        }

        return response()->json(['data' => [
            'reply' => (string) ($answer['reply'] ?? ''),
            'args' => $preview === null ? null : $args,
            'preview' => $preview,
            'results' => $answer['results'] ?? null,
            'draft_announcement' => $answer['draft_announcement'] ?? null,
        ]]);
    }

    /** Confirm a Grove proposal (only when PR #890's owner actions are installed and switched on). */
    public function confirmProposal(Request $request, string $uid): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:128']]);

        if (! $this->grove() || ! app(PlatformOwnerAuthority::class)->allowsRequest($request)) {
            throw new OwnerAppException('not_found', 'Not found.', 404);
        }

        $proposal = \App\Models\GroveOwnerProposal::query()->where('uid', $uid)->where('user_id', $request->user()->id)->first()
            ?? throw new OwnerAppException('not_found', 'That action was not found.', 404);
        $device = $request->attributes->get('owner_device');

        // Checked here so a missing password leaves the proposal pending instead of spending it.
        if ($this->catalog->action($proposal->action_key)->sensitive() && ($device->step_up_until === null || $device->step_up_until->isPast())) {
            throw new OwnerAppException('step_up_required', 'Enter your password to confirm this action.', 403);
        }

        try {
            $proposal = app(\App\Library\Assistant\Owner\OwnerActionService::class)->confirm($request->user(), $uid, $data['token']);
        } catch (\App\Library\Assistant\AssistantActionRefused $e) {
            throw new OwnerAppException($e->reason, $e->getMessage(), 409);
        }

        if ($proposal->status !== 'completed') {
            throw new OwnerAppException($proposal->status === 'stale' ? 'stale_preview' : 'refused', (string) ($proposal->result['message'] ?? 'Nothing was done.'), 409);
        }

        return response()->json(['data' => ['status' => 'completed', 'message' => (string) ($proposal->result['message'] ?? 'Done.')]]);
    }

    private function propose(Request $request, string $key, array $args): array
    {
        $service = app(\App\Library\Assistant\Owner\OwnerActionService::class);

        try {
            $proposal = $service->prepare($request->user(), $key, $args, (string) Str::uuid());
        } catch (\App\Library\Assistant\AssistantActionRefused $e) {
            throw new OwnerAppException($e->reason, $e->getMessage());
        }

        return [
            'action' => $key,
            'title' => $proposal->preview['title'],
            'lines' => $proposal->preview['lines'],
            'warnings' => $proposal->preview['effects'],
            'requires_step_up' => $this->catalog->action($key)->sensitive(),
            'fingerprint' => $proposal->state_fingerprint,
            'proposal' => ['uid' => $proposal->uid, 'token' => $service->token($proposal)],
        ];
    }

    private function grove(): bool
    {
        return class_exists(\App\Library\Assistant\Owner\OwnerActionService::class) && (bool) config('grove.owner_actions_enabled');
    }

    private function interpreter(): ?OwnerIntentInterpreter
    {
        return app()->bound(OwnerIntentInterpreter::class) ? app(OwnerIntentInterpreter::class) : null;
    }
}
