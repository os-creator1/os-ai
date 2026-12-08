<?php

namespace App\Listeners\Auth;

use Illuminate\Auth\Events\Login;

/**
 * CheckPasswordChanged kills any session whose `password_changed_at` stamp is missing or older than the
 * user's. Only the credential form used to set that stamp, so every other way of signing in
 * (impersonation / "switch back" to the owner, Google, signup, invitations, remember cookie) left a
 * user who had ever changed a password stuck in a "password recently changed" login loop.
 * Stamping on the framework Login event covers every path; a password change made AFTER this login
 * still has a newer timestamp and still revokes the session.
 */
class StampSessionPasswordVersion
{
    public function handle(Login $event): void
    {
        if ($event->guard !== 'web' || ! app()->bound('session.store')) {
            return;
        }

        session()->put('password_changed_at', $event->user->password_changed_at?->timestamp);
    }
}
