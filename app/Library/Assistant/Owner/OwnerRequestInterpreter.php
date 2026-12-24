<?php

namespace App\Library\Assistant\Owner;

use App\Library\Ai\AiRequest;
use App\Library\Ai\Enums\AiLane;
use App\Library\Ai\Enums\AiModelRoute;
use App\Library\Ai\Enums\AiUsageCategory;
use App\Library\Assistant\Intent\IntentInterpreter;
use App\Library\Assistant\Rollout\Rollout;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Reads a platform owner's sentence against the list of actions the caller offers. It returns a proposed name and
 * arguments and nothing else: preview, step-up, device checks and execution stay with whoever owns those actions. Only
 * an administrator may use it, on the platform's own AI budget, and the Grove emergency stop silences it.
 */
final class OwnerRequestInterpreter
{
    public function __construct(private readonly IntentInterpreter $interpreter, private readonly Rollout $rollout)
    {
    }

    /**
     * @param  list<array{key: string, description: string, arguments?: mixed}>  $catalog
     * @return array{action: ?string, args: array<string, mixed>, reply: string}
     */
    public function interpret(User $owner, string $request, array $catalog): array
    {
        if (! (bool) User::query()->whereKey($owner->id)->value('is_admin') || $catalog === []) {
            return ['action' => null, 'args' => [], 'reply' => 'That is not available.'];
        }

        if ($this->rollout->killed(0)) {
            return ['action' => null, 'args' => [], 'reply' => 'The assistant is stopped. The buttons still work.'];
        }

        $answer = $this->interpreter->interpret($request, array_values($catalog), fn (array $messages): AiRequest => AiRequest::forPlatform(
            actorUserId: (int) $owner->id,
            category: AiUsageCategory::AskAssistant,
            lane: AiLane::Interactive,
            route: AiModelRoute::Routine,
            messages: $messages,
            maxOutputTokens: 300,
            idempotencyKey: 'grove-owner-intent:' . $owner->id . ':' . Str::uuid(),
            jsonMode: true,
        ));

        // Only argument names the chosen action declares are passed on.
        $declared = collect($catalog)->firstWhere('key', $answer['action'])['arguments'] ?? [];
        $names = array_is_list((array) $declared) ? (array) $declared : array_keys((array) $declared);

        return ['action' => $answer['action'], 'args' => array_intersect_key($answer['args'], array_flip($names)), 'reply' => $answer['reply']];
    }
}
