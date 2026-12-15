<?php

namespace App\Library\WebsiteAnalytics;

use App\Library\Marketing\Niche;

/**
 * Which of MotionGrove's public marketing websites a platform analytics event belongs to.
 *
 * All of them (getmotiongrove.com, the photo booth domain, the photographer domain, ...) measure on the ONE platform analytics
 * property, so the Platform Owner can still see them combined. Each event carries its own website's domain (the existing
 * `landing` column, which the platform property did not use), taken from the page's Origin: the apex domain, never "www.", and
 * only a domain MotionGrove itself serves (config marketing.hosts and every niche's hosts), so nothing a visitor sends can
 * invent a new "website" in the report.
 */
final class MarketingSites
{
    /** The apex domain of a served marketing website for this host (any www form accepted), or null when it is not one of ours. */
    public function domainFor(?string $host): ?string
    {
        $host = $this->bare((string) $host);

        foreach ($this->domains() as $domain) {
            if ($host === $domain) {
                return $domain;
            }
        }

        return null;
    }

    /** The domain of the page that sent this request (its Origin, else the host the request came to). */
    public function domainForRequest(\Illuminate\Http\Request $request): ?string
    {
        $origin = (string) parse_url((string) $request->headers->get('Origin'), PHP_URL_HOST);

        return $this->domainFor($origin !== '' ? $origin : $request->getHost());
    }

    /**
     * The websites the Platform Owner can pick, in report order: domain => label.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = [];

        // Blank MARKETING_HOSTS means the platform host only (the APP_URL host), exactly as MarketingSite::servesRequest() resolves it.
        $hosts = array_values(array_filter((array) config('marketing.hosts', [])));
        if ($hosts === []) {
            $hosts = array_filter([(string) parse_url((string) config('app.url'), PHP_URL_HOST)]);
        }

        foreach ($hosts as $host) {
            $options[$this->bare((string) $host)] ??= $this->bare((string) $host).' (main site)';
        }

        foreach (Niche::keys() as $key) {
            foreach (Niche::get($key)->hosts() as $host) {
                $options[$this->bare($host)] ??= $this->bare($host).' ('.Niche::get($key)->t('id.label').')';
            }
        }

        return $options;
    }

    /** @return list<string> */
    public function domains(): array
    {
        return array_keys($this->options());
    }

    private function bare(string $host): string
    {
        $host = strtolower(trim($host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
