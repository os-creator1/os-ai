<?php

namespace App\Http\Middleware;

use App\Library\OwnerApp\Auth\OwnerSessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The boundary for /api/owner/v1. `owner.enabled` hides the whole surface; `owner.session` requires a live Owner app
 * session (never a Sanctum token or a web session).
 */
final class OwnerAppGate
{
    public function __construct(private readonly OwnerSessions $sessions)
    {
    }

    public function handle(Request $request, Closure $next, string $mode = 'session'): Response
    {
        if (! config('owner.enabled')) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Not found.']], 404);
        }

        if ($mode === 'session') {
            $device = $this->sessions->authenticate((string) $request->bearerToken());

            if ($device === null) {
                return response()->json(['error' => ['code' => 'unauthenticated', 'message' => 'Sign in again.']], 401);
            }

            $request->attributes->set('owner_device', $device);
            $request->setUserResolver(fn () => $device->user);
            \Illuminate\Support\Facades\Auth::setUser($device->user);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
