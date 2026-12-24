<?php

namespace App\Library\Assistant\Integration;

use App\Library\Assistant\Owner\OwnerRequestInterpreter;
use App\Library\OwnerApp\Ai\OwnerIntentInterpreter;
use App\Models\User;

/**
 * Grove behind the Owner app's AI seam (os-creator1/os-ai#895). Loaded only when that interface exists; the Owner app
 * still previews, steps up and executes through its own catalogue.
 */
final class OwnerAppInterpreter implements OwnerIntentInterpreter
{
    public function __construct(private readonly OwnerRequestInterpreter $interpreter)
    {
    }

    public function interpret(User $owner, string $request, array $catalog): array
    {
        return $this->interpreter->interpret($owner, $request, $catalog);
    }
}
