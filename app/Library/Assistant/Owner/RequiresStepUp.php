<?php

namespace App\Library\Assistant\Owner;

/** An owner action that must not run on a signed-in session alone. */
interface RequiresStepUp
{
    /** @param array<string, mixed> $params the resolved parameters about to run */
    public function requiresStepUp(array $params): bool;
}
