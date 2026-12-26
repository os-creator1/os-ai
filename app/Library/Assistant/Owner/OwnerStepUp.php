<?php

namespace App\Library\Assistant\Owner;

use App\Models\User;

/**
 * The calling app's proof that the person just re-authenticated (biometric, password, trusted device). Nothing is bound
 * by default, so a step-up action is refused until an app that can prove it binds one.
 */
interface OwnerStepUp
{
    public function verified(User $owner, string $actionKey): bool;
}
