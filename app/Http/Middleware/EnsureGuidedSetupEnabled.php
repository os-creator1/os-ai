<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Guided setup does not exist at all while its switch is off. */
class EnsureGuidedSetupEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('guided_setup.enabled'), 404);

        return $next($request);
    }
}
