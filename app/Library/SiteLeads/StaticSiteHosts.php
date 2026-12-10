<?php

namespace App\Library\SiteLeads;

/**
 * Which hostnames serve which static site (sites/<key>/site), read from the committed registry
 * (config('site_leads.sites'), from sites/site-leads.json). An entry opts in with an explicit `hosts` list of bare
 * apex hostnames, e.g. "hosts": ["zandz360.com"]. Nothing is inferred: a site whose entry has no `hosts` is never served
 * by hostname, and the `origins` list (which also holds preview and lead-posting origins) is never used for this.
 *
 * A host is used only when it is a plain lowercase DNS name (no wildcard, no port, no IP address, no `www.` prefix: the
 * www form is derived), it is not the platform's own host, it is listed by exactly one site, and that site's folder
 * has a site/index.html. Anything else is treated as not registered. `www.<host>` resolves too, flagged so the caller
 * redirects it to the apex.
 */
final class StaticSiteHosts
{
    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9_-]{1,63}$/';

    private const HOST_PATTERN = '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    /** @var array<string, array{key: string, root: string}>|null */
    private ?array $map = null;

    public static function sitesRoot(): string
    {
        return (string) config('site_leads.static_root', base_path('sites'));
    }

    /**
     * @return ?array{key: string, host: string, root: string, www: bool}  root = the site's real directory path
     */
    public function resolve(string $host): ?array
    {
        $host = strtolower(rtrim(trim($host), '.'));
        $www = str_starts_with($host, 'www.');
        $apex = $www ? substr($host, 4) : $host;
        $entry = $this->map()[$apex] ?? null;

        return $entry === null ? null : ['key' => $entry['key'], 'host' => $apex, 'root' => $entry['root'], 'www' => $www];
    }

    /** @return array<int, string> anchored host patterns for TrustHosts: each registered host and its www form */
    public function trustedHostPatterns(): array
    {
        $patterns = [];

        foreach (array_keys($this->map()) as $host) {
            $patterns[] = '^'.preg_quote($host, '#').'$';
            $patterns[] = '^'.preg_quote('www.'.$host, '#').'$';
        }

        return $patterns;
    }

    /** @return array<string, string> host => site key, for every usable registration */
    public function hosts(): array
    {
        return array_map(fn (array $entry) => $entry['key'], $this->map());
    }

    /** @return array<string, array{key: string, root: string}> */
    private function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }

        $platformHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $claims = [];

        foreach ((array) config('site_leads.sites', []) as $key => $entry) {
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1 || ! is_array($entry) || ! is_array($entry['hosts'] ?? null)) {
                continue;
            }

            $root = realpath(self::sitesRoot().DIRECTORY_SEPARATOR.$key.DIRECTORY_SEPARATOR.'site');

            if ($root === false || ! is_file($root.DIRECTORY_SEPARATOR.'index.html')) {
                continue;
            }

            foreach ($entry['hosts'] as $host) {
                $host = is_string($host) ? strtolower(trim($host)) : '';

                if (preg_match(self::HOST_PATTERN, $host) !== 1 || str_starts_with($host, 'www.') || $host === $platformHost || filter_var($host, FILTER_VALIDATE_IP) !== false) {
                    continue;
                }

                $claims[$host][$key] = $root;
            }
        }

        $map = [];

        foreach ($claims as $host => $owners) {
            // A host claimed by two sites belongs to neither: never guess which one the visitor meant.
            if (count($owners) === 1) {
                $key = (string) array_key_first($owners);
                $map[(string) $host] = ['key' => $key, 'root' => $owners[$key]];
            }
        }

        return $this->map = $map;
    }
}
