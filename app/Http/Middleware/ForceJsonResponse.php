<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class ForceJsonResponse
{
    /**
     * Handle an incoming request.
     *
     * @param  Request  $request
     * @param  Closure  $next
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');

        // A real multipart upload (a photo from the phone) must keep its own Content-Type, or its boundary is lost and every field and
        // file vanishes. Everything else is still treated as JSON, as before.
        if (! str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'multipart/form-data')) {
            $request->headers->set('Content-Type', 'application/json');
        }

        return $next($request);
    }
}
