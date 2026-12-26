<?php

namespace App\Http\Middleware;

use App\Library\GuidedSetup\Connections\ConnectionFlow;
use App\Library\GuidedSetup\Connections\ConnectionGuide;
use App\Models\GuidedSetupSession;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brings somebody back to guided setup after they connect a service on its own screen. It does nothing unless they
 * started that connection from setup: then a finished authorization returns them automatically, and until then the
 * connection screen carries a "Back to setup" bar. The connection screens and callbacks themselves are unchanged.
 */
class GuidedSetupReturn
{
    private const CALLBACKS = [
        'customer.email.oauth.callback' => ['email'],
        'customer.calendar-connection.oauth.callback' => ['calendar'],
        'customer.gbp.oauth.callback' => ['google_profile'],
        'customer.business.stripe.connect-existing.callback' => ['payments'],
    ];

    private const SCREENS = [
        'customer.workspaces.businesses.email.show' => ['email'],
        'customer.calendar-connection.show' => ['calendar'],
        'customer.workspaces.businesses.gbp.index' => ['google_profile'],
        'customer.workspaces.businesses.payments.connect.show' => ['payments'],
        'customer.workspaces.businesses.text-messaging.show' => ['phone', 'sms'],
        'customer.workspaces.businesses.website.domains.index' => ['domain'],
        'customer.workspaces.businesses.website.tracking.index' => ['analytics', 'search_console'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! config('guided_setup.enabled') || ! $request->isMethod('GET') || Auth::id() === null) {
            return $response;
        }

        $route = (string) $request->route()?->getName();

        if (! isset(self::CALLBACKS[$route]) && ! isset(self::SCREENS[$route])) {
            return $response;
        }

        $pending = app(ConnectionFlow::class)->pending();
        $session = $pending === null ? null : GuidedSetupSession::query()->where('uid', $pending['session'])->first();

        if ($session === null || ! in_array($pending['key'], self::CALLBACKS[$route] ?? self::SCREENS[$route], true)) {
            return $response;
        }

        $card = app(ConnectionGuide::class)->card(Auth::user(), $session, $pending['key']);
        $back = route('customer.guided-setup.connections.return', ['session' => $session->uid]);

        if (isset(self::CALLBACKS[$route])) {
            // A callback that still needs a choice (which location, which calendar) stays where it was going.
            if ($response instanceof RedirectResponse && ($card['status'] === 'connected' || session('status') === 'error')) {
                $response->setTargetUrl($back);
                session()->reflash();
            }

            return $response;
        }

        if ($card['status'] === 'connected' && $response->isSuccessful()) {
            return redirect()->to($back);
        }

        $html = $response->getContent();

        if ($response->isSuccessful() && is_string($html) && str_contains((string) $response->headers->get('content-type'), 'text/html') && str_contains($html, '</body>')) {
            $bar = view('customer.guided-setup._return-bar', ['url' => $back, 'title' => $card['title']])->render();
            $response->setContent(substr_replace($html, $bar.'</body>', strrpos($html, '</body>'), 7));
        }

        return $response;
    }
}
