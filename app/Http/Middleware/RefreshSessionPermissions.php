<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Repositories\Contracts\AccountRepository;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Reconcile a persisted web login before any route gate or pending approval can use its permission snapshot. */
final class RefreshSessionPermissions
{
    public function handle(Request $request, Closure $next)
    {
        $guard = Auth::guard('web');
        $session = $request->session();
        if ($session->has($guard->getName()) && $session->has('permissions')) {
            $actor = $guard->user();
            if (! $actor instanceof User || (string) $actor->getAuthIdentifier() !== (string) $session->get($guard->getName())) {
                $session->forget('permissions');
            } else {
                // A dual-portal administrator has a distinct customer grant. Never union them.
                $current = $actor->is_admin && $actor->active_portal === 'admin'
                    ? ($actor->fresh()?->getPermissions() ?? collect())
                    : app(AccountRepository::class)->durablePermissions($actor, true);
                // Keep any narrower session limits. Newly granted rights still require a fresh login.
                $session->put('permissions', collect($session->get('permissions'))->intersect($current)->values());
            }
        }

        return $next($request);
    }
}
