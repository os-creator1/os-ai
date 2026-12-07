<?php

namespace App\Library\Seo\Backlinks;

use App\Library\ExternalSite\ExternalSiteConfig;
use App\Library\ExternalSite\FetchResult;
use App\Library\ExternalSite\RobotsPolicy;
use App\Library\ExternalSite\SafeFetcher;
use App\Library\ExternalSite\UrlResolver;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * One bounded, polite public-page check, through the repo's safe external-fetch infrastructure (SafeFetcher: SSRF guard,
 * public addresses only, redirect / size / time limits). It NEVER leaves the page's own host (allowed hosts = that host),
 * obeys robots.txt for the External Site token, follows no links itself and runs no JavaScript.
 *
 * Outcome classification is the trust boundary of the whole module:
 *   ok         the page was read: its content may create or verify evidence
 *   missing    the server answered 404 / 410: the page is gone (a fact about that URL only)
 *   blocked    robots.txt forbids it, or the safe fetcher refused the address: we never read it, so it proves nothing
 *   transient  anything else (timeout, DNS, 403, 429, 5xx...): "Check pending". It proves NOTHING either way and callers
 *              must keep the last verified result untouched.
 */
final class BacklinkPageChecker
{
    private const REFUSED = ['url_malformed', 'scheme_not_allowed', 'port_not_allowed', 'private_destination', 'ip_literal_not_allowed',
        'credentials_in_url', 'host_not_allowed', 'foreign_domain', 'too_many_redirects', 'redirect_loop'];

    /** @var array<string, RobotsPolicy> per request lifetime, keyed by host */
    private array $robots = [];

    public function __construct(
        private readonly SafeFetcher $fetcher,
        private readonly ExternalSiteConfig $config,
    ) {
    }

    public function check(string $url): PageSnapshot
    {
        $host = BacklinkUrl::hostOf($url);

        if ($host === null) {
            return new PageSnapshot(PageSnapshot::BLOCKED, $url, 0, 'url_malformed');
        }

        $hosts = BacklinkUrl::fetchHosts($host);

        if (! $this->robotsFor($url, $hosts)->allows((string) (parse_url($url, PHP_URL_PATH) ?: '/'))) {
            return new PageSnapshot(PageSnapshot::BLOCKED, $url, 0, 'blocked_by_robots');
        }

        return $this->snapshot($url, $this->fetcher->fetch($url, $hosts));
    }

    /** Own-destination probe (is the link target alive?). Same safe fetcher; our own site needs no robots check. */
    public function probeDestination(string $url): PageSnapshot
    {
        $host = BacklinkUrl::hostOf($url);

        if ($host === null) {
            return new PageSnapshot(PageSnapshot::BLOCKED, $url, 0, 'url_malformed');
        }

        return $this->snapshot($url, $this->fetcher->fetch($url, BacklinkUrl::fetchHosts($host)));
    }

    private function snapshot(string $url, FetchResult $result): PageSnapshot
    {
        if ($result->error !== null) {
            return in_array($result->error, self::REFUSED, true)
                ? new PageSnapshot(PageSnapshot::BLOCKED, $url, $result->status, $result->error)
                : new PageSnapshot(PageSnapshot::TRANSIENT, $url, $result->status, $result->error);
        }

        if (in_array($result->status, [404, 410], true)) {
            return new PageSnapshot(PageSnapshot::MISSING, $url, $result->status);
        }

        if (! $result->ok()) {
            return new PageSnapshot(PageSnapshot::TRANSIENT, $url, $result->status, 'http_' . $result->status);
        }

        return $this->parse($url, $result);
    }

    private function parse(string $url, FetchResult $result): PageSnapshot
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $result->body, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return new PageSnapshot(PageSnapshot::TRANSIENT, $url, $result->status, 'unreadable_html');
        }

        $xpath = new DOMXPath($dom);
        $base = $result->finalUrl !== '' ? $result->finalUrl : $url;

        $links = [];
        $max = $this->config->maxLinksPerPage() * 4;

        foreach ($xpath->query('//a[@href]') ?: [] as $a) {
            /** @var DOMElement $a */
            $href = trim($a->getAttribute('href'));

            if ($href === '' || preg_match('/^(#|mailto:|tel:|javascript:|data:)/i', $href) === 1) {
                continue;
            }

            $absolute = UrlResolver::resolve($base, $href);

            if ($absolute === null || ! preg_match('#^https?://#i', $absolute)) {
                continue;
            }

            $links[] = [
                'url' => $absolute,
                'text' => mb_substr(trim(preg_replace('/\s+/u', ' ', $a->textContent) ?? ''), 0, 160),
                'rel' => strtolower(trim($a->getAttribute('rel'))),
            ];

            if (count($links) >= $max) {
                break;
            }
        }

        $headings = [];

        foreach ($xpath->query('//h1|//h2|//h3') ?: [] as $h) {
            $text = trim(preg_replace('/\s+/u', ' ', $h->textContent) ?? '');

            if ($text !== '') {
                $headings[] = mb_substr($text, 0, 160);
            }

            if (count($headings) >= 40) {
                break;
            }
        }

        foreach ($xpath->query('//script|//style|//noscript|//template') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        // Block boundaries become sentence boundaries, so a heading is never glued onto the paragraph that follows it.
        foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6|//p|//li|//td|//th|//blockquote|//figcaption|//div') ?: [] as $node) {
            $ends = preg_match('/[.!?:]\s*$/u', (string) $node->textContent) === 1;
            $node->appendChild($dom->createTextNode($ends ? ' ' : '. '));
        }

        $titleNode = $xpath->query('//title')->item(0);
        $body = $xpath->query('//body')->item(0);
        $text = trim(preg_replace('/\s+/u', ' ', (string) ($body?->textContent ?? $dom->textContent)) ?? '');

        return new PageSnapshot(
            PageSnapshot::OK,
            $url,
            $result->status,
            null,
            mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $titleNode?->textContent) ?? ''), 0, 255),
            $headings,
            mb_substr($text, 0, 200_000),
            $links,
        );
    }

    /** @param list<string> $hosts */
    private function robotsFor(string $url, array $hosts): RobotsPolicy
    {
        $host = (string) BacklinkUrl::hostOf($url);

        if (isset($this->robots[$host])) {
            return $this->robots[$host];
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME)) ?: 'https';
        $port = parse_url($url, PHP_URL_PORT);
        $origin = $scheme . '://' . (string) parse_url($url, PHP_URL_HOST) . ($port ? ':' . $port : '');

        $result = $this->fetcher->fetch($origin . '/robots.txt', $hosts, 'text/plain,*/*;q=0.1', ['text/plain', 'text/html', 'application/octet-stream'], 500_000);

        // Same rule as the site crawler: a readable robots.txt is obeyed; a missing or unreadable one means unrestricted.
        return $this->robots[$host] = $result->ok()
            ? RobotsPolicy::parse($result->body, $this->config->robotsToken())
            : RobotsPolicy::allowAll();
    }
}
