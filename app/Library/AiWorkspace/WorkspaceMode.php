<?php

namespace App\Library\AiWorkspace;

use App\Library\Navigation\CustomerShellComposer;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Classic or AI workspace, stored per user (users.workspace_mode), so it follows the
 * person across devices and Businesses. It only chooses what Home shows: no route,
 * permission or module depends on it. Anything unset or unknown is Classic.
 */
final class WorkspaceMode
{
    public const CLASSIC = 'classic';

    public const AI = 'ai';

    /** @return array<int, string> */
    public static function values(): array
    {
        return [self::CLASSIC, self::AI];
    }

    public static function enabled(): bool
    {
        return (bool) config('ai_workspace.enabled');
    }

    public static function forUser(?Authenticatable $user): string
    {
        return ($user->workspace_mode ?? null) === self::AI ? self::AI : self::CLASSIC;
    }

    /** Whether this signed-in person gets the AI workspace chrome at all (flag on, customer portal). */
    public static function availableTo(?Authenticatable $user): bool
    {
        return self::enabled() && $user instanceof User && CustomerShellComposer::isCustomerPortal($user) && $user->can('access_backend');
    }
}
