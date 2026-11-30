<?php

namespace App\Library\Forms\Embed;

/**
 * Turns whatever a client pastes ("https://www.example.com/contact?x=1#top", "example.com/page") into the one exact
 * HTTPS origin that would be authorised to frame a form. www and non-www are different origins and stay different.
 * Never a wildcard, never a path, never credentials, never an IP address or a single-label host.
 */
final class ExternalOrigin
{
    /** @return ?string `https://host[:port]`, or null when the input cannot name a safe origin */
    public static function normalize(string $input): ?string
    {
        $input = trim($input);

        if ($input === '' || strlen($input) > 2048 || preg_match('/[\s\x00-\x1f*]/', $input)) {
            return null;
        }

        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $input)) {
            if (str_starts_with($input, '//')) {
                $input = 'https:'.$input;
            } elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $input) && ! preg_match('#^[^/]+:\d+(/|$)#', $input)) {
                return null; // javascript:, data:, mailto: ...
            } else {
                $input = 'https://'.$input;
            }
        }

        $parts = parse_url($input);

        if ($parts === false || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));

        if ($host === '' || ! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false || str_starts_with($host, '[')) {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }

        $port = $parts['port'] ?? null;

        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        return 'https://'.$host.($port !== null && $port !== 443 ? ':'.$port : '');
    }
}
