<?php

namespace App\Library\OwnerApp\Ai;

use App\Models\User;

/**
 * Turns a sentence into an answer and, at most, a PROPOSED action name and arguments. A proposal is previewed through
 * the same catalog as a tapped button and nothing runs without confirmation. Bound to OwnerAssistant.
 */
interface OwnerIntentInterpreter
{
    /**
     * @param list<array{key: string, description: string, arguments: list<string>}> $catalog the only actions it may name
     * @param array{account?: ?string, timezone?: ?string} $context what is on the owner's screen
     * @return array{action: ?string, args: array<string, mixed>, reply: string, results?: array, draft_announcement?: array}
     */
    public function interpret(User $owner, string $request, array $catalog, array $context = []): array;
}
