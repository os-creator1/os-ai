<?php

namespace App\Library\OwnerApp\Ai;

use App\Models\User;

/**
 * The one seam between the Owner app and an AI engine. It turns a sentence into a PROPOSED action name and arguments,
 * nothing more: the Owner app previews it through the same catalog as a tapped button and nothing runs without
 * confirmation. Grove AI (docs/ai/GROVE-AI-CONTRACT.md, PR #890) does not yet interpret owner requests, so no
 * implementation is bound in production; binding one plus OWNER_APP_AI_ENABLED turns the screen on.
 */
interface OwnerIntentInterpreter
{
    /**
     * @param list<array{key: string, description: string, arguments: list<string>}> $catalog the only actions it may name
     * @return array{action: ?string, args: array<string, mixed>, reply: string}
     */
    public function interpret(User $owner, string $request, array $catalog): array;
}
