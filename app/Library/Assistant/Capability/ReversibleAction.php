<?php

namespace App\Library\Assistant\Capability;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\AssistantContext;

/**
 * An executed action that can be put back. The inverse is only a REQUEST for another action: it is prepared,
 * previewed and confirmed exactly like any other, so undo can never do something the actor could not do.
 */
interface ReversibleAction
{
    /**
     * @param  array<string, mixed>  $resolved
     * @param  array<string, mixed>  $details  the outcome details recorded at execution
     * @return array{0: string, 1: array<string, mixed>}|null  [tool key, args]
     */
    public function inverse(AssistantContext $context, array $resolved, array $details): ?array;
}
