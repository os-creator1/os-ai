<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\WebsiteAnalytics\AnalyticsHandoff;
use App\Library\WebsiteAnalytics\AnalyticsRecorder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two ends of the opaque visit handoff between a photo booth domain and the platform's /book-demo
 * (see AnalyticsHandoff). Anonymous; trusts only an opaque property key. A bot, prefetch, Global Privacy Control or Do Not
 * Track request gets nothing, exactly like the collection endpoint.
 */
class WebsiteAnalyticsHandoffController extends Controller
{
    private const MAX_BODY = 1024;

    public function __construct(private readonly AnalyticsHandoff $handoff) {}

    /** Called from the originating page (often another domain): returns {"t": token} or an empty 204. */
    public function issue(Request $request): Response
    {
        $payload = $this->payload($request);
        $token = $payload === null ? null : $this->handoff->issue(
            $this->str($payload['k'] ?? null), $this->str($payload['v'] ?? null), $this->str($payload['s'] ?? null),
            $this->str($payload['c'] ?? null), $this->str($payload['d'] ?? null),
        );

        return $this->reply($token === null ? null : ['t' => $token], true);
    }

    /** Called by the booking page, same origin: returns the visit it continues, or an empty 204. */
    public function redeem(Request $request): Response
    {
        $payload = $this->payload($request);
        $held = $payload === null ? null : $this->handoff->redeem(
            $this->str($payload['t'] ?? null), $this->str($payload['k'] ?? null), $this->str($payload['d'] ?? null),
        );

        return $this->reply($held, false);
    }

    /** @return ?array<string, mixed> */
    private function payload(Request $request): ?array
    {
        $body = (string) $request->getContent();

        if ($body === '' || strlen($body) > self::MAX_BODY || AnalyticsRecorder::ignoredClient($request)) {
            return null;
        }

        $payload = json_decode($body, true);

        return is_array($payload) ? $payload : null;
    }

    /** @param ?array<string, mixed> $json */
    private function reply(?array $json, bool $crossOrigin): Response
    {
        $response = $json === null ? response('', 204) : response()->json($json);
        $response->headers->set('Cache-Control', 'no-store');

        if ($crossOrigin) {
            $response->headers->set('Access-Control-Allow-Origin', '*');
        }

        return $response;
    }

    private function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 64) : null;
    }
}
