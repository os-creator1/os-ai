<?php

namespace App\Library\Seo\Backlinks;

/** Small, pure helpers: venue-name keys, URL normalisation, host comparison. */
final class BacklinkUrl
{
    public static function nameKey(string $name): string
    {
        $key = mb_strtolower(trim($name));
        $key = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $key) ?? $key;
        $key = preg_replace('/^(the)\s+/u', '', trim($key)) ?? $key;
        $key = trim(preg_replace('/\s+/u', ' ', $key) ?? $key);

        return mb_substr($key, 0, 191);
    }

    /** A clean absolute http(s) URL without fragment, or null when the input is not one. Host lower-cased. */
    public static function normalize(?string $raw): ?string
    {
        $raw = trim((string) $raw);

        if ($raw === '' || strlen($raw) > 2048 || preg_match('/[\x00-\x20\x7F<>"\']/', $raw) === 1) {
            return null;
        }

        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)) {
            $raw = 'https://' . $raw;
        }

        $parts = parse_url($raw);

        if ($parts === false || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = self::host((string) $parts['host']);

        if (! str_contains($host, '.') || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return null;
        }

        $url = strtolower((string) $parts['scheme']) . '://' . $host;

        if (isset($parts['port'])) {
            $url .= ':' . (int) $parts['port'];
        }

        $path = (string) ($parts['path'] ?? '');
        $url .= $path === '' ? '/' : $path;

        if (isset($parts['query']) && $parts['query'] !== '') {
            $url .= '?' . $parts['query'];
        }

        return $url;
    }

    public static function host(string $host): string
    {
        $host = strtolower(trim($host, ". \t"));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    public static function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? self::host($host) : null;
    }

    /** SafeFetcher compares the literal host, so both the bare and the www form are offered. @return list<string> */
    public static function fetchHosts(string $host): array
    {
        $bare = self::host($host);

        return [$bare, 'www.' . $bare];
    }

    public static function isOwnHost(string $host, array $ownHosts): bool
    {
        $host = self::host($host);

        foreach ($ownHosts as $own) {
            if ($host === self::host($own)) {
                return true;
            }
        }

        return false;
    }
}
