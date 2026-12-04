<?php

namespace App\Http\Routing;

use App\Library\FreeTools\Context;
use Illuminate\Http\Request;
use Illuminate\Routing\Matching\ValidatorInterface;
use Illuminate\Routing\Route;

/**
 * Lets a route answer ONLY on a photo booth landing host (marketing.landing.photobooth_hosts, read at request time), and
 * stay invisible everywhere else so another route with the same path (the signed-in app's /website) still matches there.
 * A route opts in with ->defaults('landing_host_only', true).
 */
final class LandingHostOnly implements ValidatorInterface
{
    public function matches(Route $route, Request $request): bool
    {
        return ($route->defaults['landing_host_only'] ?? false) !== true || Context::isLandingHost($request);
    }
}
