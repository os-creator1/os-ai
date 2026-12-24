<?php

namespace App\Library\Website\Domains;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Does https://<host>/ really answer, with a certificate the visitor's browser would accept? TLS verification stays ON
 * (a failed handshake is "not serving yet"). A plain class so tests bind a double and never touch the network.
 */
class HttpsProbe
{
    public function isServing(string $host): bool
    {
        try {
            $response = Http::timeout(8)->withoutRedirecting()->get('https://'.$host.'/');

            // Any answer below 500 means TLS verified and our app routed the Host (a 301 to the canonical host counts).
            return $response->status() < 500;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * One GET with TLS verification ON and redirects NOT followed. Null when the request could not be completed (no
     * trusted certificate for the host, nothing listening, timeout).
     *
     * @return ?array{status: int, location: string, body: string}
     */
    public function fetch(string $url): ?array
    {
        try {
            $response = Http::timeout(15)->withoutRedirecting()->get($url);

            return ['status' => $response->status(), 'location' => (string) $response->header('Location'), 'body' => $response->body()];
        } catch (Throwable) {
            return null;
        }
    }
}
