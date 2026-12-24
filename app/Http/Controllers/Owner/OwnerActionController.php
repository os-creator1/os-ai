<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Library\OwnerApp\Actions\OwnerActionCatalog;
use App\Library\OwnerApp\Ai\OwnerIntentInterpreter;
use App\Library\OwnerApp\OwnerAppException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Preview and confirm for every change the app can make, plus the (flagged) AI request entry point. */
class OwnerActionController extends Controller
{
    public function __construct(private readonly OwnerActionCatalog $catalog)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => ['actions' => $this->catalog->runner()->discover(), 'ai_available' => $this->interpreter() !== null]]);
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

    /** A sentence in, at most a PREVIEW out. Nothing is executed from here. */
    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate(['request' => ['required', 'string', 'max:500']]);
        $interpreter = $this->interpreter()
            ?? throw new OwnerAppException('ai_unavailable', 'The assistant is not available yet. Use Accounts and Actions.', 409);

        $runner = $this->catalog->runner();
        $proposal = $interpreter->interpret($request->user(), $data['request'], $runner->discover());
        $preview = null;

        if (($proposal['action'] ?? null) !== null) {
            $preview = $runner->preview($request->user(), (string) $proposal['action'], (array) ($proposal['args'] ?? []));
        }

        return response()->json(['data' => [
            'reply' => (string) ($proposal['reply'] ?? ''),
            'args' => $preview === null ? null : (array) $proposal['args'],
            'preview' => $preview,
        ]]);
    }

    private function interpreter(): ?OwnerIntentInterpreter
    {
        return config('owner.ai_enabled') && app()->bound(OwnerIntentInterpreter::class) ? app(OwnerIntentInterpreter::class) : null;
    }
}
