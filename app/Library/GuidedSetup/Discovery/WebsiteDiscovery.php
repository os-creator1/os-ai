<?php

namespace App\Library\GuidedSetup\Discovery;

use App\Library\ExternalSite\ExternalSiteConfig;
use App\Library\ExternalSite\ExternalSiteException;
use App\Library\ExternalSite\RobotsPolicy;
use App\Library\ExternalSite\SafeFetcher;
use App\Library\ExternalSite\UrlGuard;

/**
 * Reads a handful of pages of ONE public website, only through SafeFetcher (which validates and pins every
 * request and redirect through UrlGuard), within page, byte and time limits, honouring robots.txt. The owner
 * asked us to read this address; we never read any other site it links to.
 */
final class WebsiteDiscovery
{
    private const PAGE_KINDS = [
        'pricing' => '/pric|package|rates|investment|collections/i',
        'services' => '/service|offer|what we do|rentals?/i',
        'faq' => '/faq|question/i',
        'contact' => '/contact|get in touch/i',
        'booking' => '/book|reserve|availability|how it works/i',
        'policy' => '/terms|cancel|policy|policies|refund/i',
        'about' => '/about/i',
    ];

    public function __construct(
        private readonly SafeFetcher $fetcher,
        private readonly UrlGuard $guard,
        private readonly HtmlPageReader $pages,
        private readonly TextFactExtractor $text,
    ) {
    }

    /**
     * @return array{url: string, facts: list<Fact>, pages: list<array{url: string, title: string, kind: string}>, text: string}
     *
     * @throws ExternalSiteException when the address is not one we may read, or its first page cannot be read
     */
    public function discover(string $address): array
    {
        $start = $this->normalize($address);
        $target = $this->guard->validate($start);
        $bare = preg_replace('/^www\./', '', $target->host) ?? $target->host;
        $hosts = array_values(array_unique([$target->host, $bare, 'www.'.$bare]));
        $config = ExternalSiteConfig::fromConfig();
        $deadline = microtime(true) + (int) config('guided_setup.website.max_seconds', 60);
        $limit = max(1, (int) config('guided_setup.website.max_pages', 8));

        $home = $this->fetcher->fetch($target->url, $hosts);

        if (! $home->ok()) {
            throw new ExternalSiteException($home->error ?? 'http_error');
        }

        $origin = parse_url($home->finalUrl, PHP_URL_SCHEME).'://'.parse_url($home->finalUrl, PHP_URL_HOST);
        $robotsFetch = $this->fetcher->fetch($origin.'/robots.txt', $hosts, 'text/plain', ['text/plain'], 500000);
        $robots = $robotsFetch->ok() ? RobotsPolicy::parse($robotsFetch->body, $config->robotsToken()) : RobotsPolicy::allowAll();

        $facts = [];
        $visited = [];
        $summary = [];
        $allText = [];
        $queue = [['url' => $home->finalUrl, 'kind' => 'home', 'result' => $home]];
        $queued = [$this->key($home->finalUrl) => true];
        $stylesheet = null;

        for ($i = 0; $i < count($queue) && count($visited) < $limit && microtime(true) < $deadline; $i++) {
            ['url' => $url, 'kind' => $kind] = $queue[$i];
            $result = $queue[$i]['result'] ?? null;

            if ($result === null) {
                if (! $robots->allows((string) (parse_url($url, PHP_URL_PATH) ?: '/'))) {
                    continue;
                }

                usleep($config->requestDelayMs() * 1000);
                $result = $this->fetcher->fetch($url, $hosts);
            }

            if (! $result->ok()) {
                continue;
            }

            $visited[] = $url;
            $page = $this->pages->read($result->body, $result->finalUrl);
            $summary[] = ['url' => $result->finalUrl, 'title' => mb_substr($page['title'], 0, 150), 'kind' => $kind];
            $context = match ($kind) {
                'pricing', 'services', 'faq', 'contact', 'home' => $kind,
                default => 'other',
            };
            $facts = [...$facts, ...$page['facts'], ...$this->text->extract($page['blocks'], $context)];
            $allText[] = '## '.$result->finalUrl."\n".implode("\n", array_map(fn (Block $b) => $b->text, $page['blocks']));

            if ($kind !== 'home') {
                continue;
            }

            if (! array_filter($facts, fn (Fact $f) => $f->field === 'business.name') && $page['title'] !== '') {
                $name = trim((string) preg_split('/\s+[|\-–—:]\s+/u', $page['title'])[0]);

                if ($name !== '' && mb_strlen($name) <= 80 && strcasecmp($name, 'home') !== 0) {
                    $facts[] = Fact::single('business.name', $name, Fact::LOW, 'Page title: '.$page['title']);
                }
            }

            $stylesheet = $page['stylesheets'][0] ?? null;

            foreach (self::PAGE_KINDS as $linkKind => $pattern) {
                foreach ($page['links'] as $link) {
                    $host = strtolower((string) parse_url($link['url'], PHP_URL_HOST));
                    $path = (string) parse_url($link['url'], PHP_URL_PATH);

                    if (! in_array($host, $hosts, true) || isset($queued[$this->key($link['url'])])
                        || preg_match('/\.(pdf|jpe?g|png|gif|webp|svg|zip|mp4)$/i', $path) === 1
                        || (preg_match($pattern, $path) !== 1 && preg_match($pattern, $link['anchor']) !== 1)) {
                        continue;
                    }

                    $queued[$this->key($link['url'])] = true;
                    $queue[] = ['url' => $link['url'], 'kind' => $linkKind];
                    break;
                }
            }

            foreach ($page['links'] as $link) {
                if (in_array(strtolower((string) parse_url($link['url'], PHP_URL_HOST)), $hosts, true) && $link['anchor'] !== '' && count($facts) < 600) {
                    $facts[] = new Fact('site.page', Fact::slug((string) parse_url($link['url'], PHP_URL_PATH) ?: 'home'), ['url' => $link['url'], 'title' => $link['anchor']], Fact::HIGH, $link['anchor']);
                }
            }
        }

        if ($stylesheet !== null && microtime(true) < $deadline) {
            $css = $this->fetcher->fetch($stylesheet, $hosts, 'text/css', ['text/css'], 400000);

            if ($css->ok()) {
                $facts = [...$facts, ...$this->pages->colorsFromCss($css->body, 'Stylesheet of the website')];
            }
        }

        return ['url' => $home->finalUrl, 'facts' => $facts, 'pages' => $summary, 'text' => implode("\n\n", $allText)];
    }

    /** "mybusiness.com" is what people type; a scheme is added, nothing else is changed. */
    public function normalize(string $address): string
    {
        $address = trim($address);

        if ($address !== '' && preg_match('#^[a-z][a-z0-9+.\-]*://#i', $address) !== 1) {
            $address = 'https://'.ltrim($address, '/');
        }

        return $address;
    }

    private function key(string $url): string
    {
        return strtolower(rtrim((string) preg_replace('/[?#].*$/', '', preg_replace('#^https?://(www\.)?#i', '', $url) ?? $url), '/'));
    }
}
