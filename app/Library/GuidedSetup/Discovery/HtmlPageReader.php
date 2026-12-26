<?php

namespace App\Library\GuidedSetup\Discovery;

use App\Library\ExternalSite\UrlResolver;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Reads one bounded HTML document: its readable text as blocks, the structured facts it declares (JSON-LD, meta,
 * links, logo, colours) and the same-site links worth visiting next. Nothing is executed and nothing is fetched
 * from here; the network stays behind SafeFetcher.
 */
final class HtmlPageReader
{
    private const BLOCK_TAGS = ['p', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'section', 'article', 'td', 'th', 'dt', 'dd', 'summary', 'address', 'tr', 'ul', 'ol', 'table', 'header', 'footer', 'main', 'blockquote', 'details', 'aside', 'br'];

    private const SKIP_TAGS = ['script', 'style', 'noscript', 'svg', 'template', 'iframe', 'select', 'button', 'form', 'nav'];

    /**
     * @return array{blocks: list<Block>, facts: list<Fact>, links: list<array{url: string, anchor: string}>, stylesheets: list<string>, title: string}
     */
    public function read(string $html, string $pageUrl): array
    {
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = (string) mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1');
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return ['blocks' => [], 'facts' => [], 'links' => [], 'stylesheets' => [], 'title' => ''];
        }

        $xp = new DOMXPath($dom);
        $title = $this->clean((string) $xp->evaluate('string(//title[1])'));
        $facts = [...$this->structuredData($xp, $pageUrl), ...$this->meta($xp, $pageUrl), ...$this->socialsAndContactLinks($xp, $pageUrl), ...$this->logoAndColors($xp, $pageUrl, $html)];

        $links = [];
        foreach ($xp->query('//a[@href]') ?: [] as $a) {
            $url = $a instanceof DOMElement ? UrlResolver::resolve($pageUrl, trim($a->getAttribute('href'))) : null;

            if ($url !== null && ! isset($links[$url]) && count($links) < 200) {
                $links[$url] = ['url' => $url, 'anchor' => mb_substr($this->clean($a->textContent), 0, 80)];
            }
        }

        $stylesheets = [];
        foreach ($xp->query('//link[@rel="stylesheet"][@href]') ?: [] as $link) {
            $url = $link instanceof DOMElement ? UrlResolver::resolve($pageUrl, $link->getAttribute('href')) : null;

            if ($url !== null) {
                $stylesheets[] = $url;
            }
        }

        $blocks = [];
        $buffer = '';
        $level = 0;
        $body = $xp->query('//body')->item(0);

        if ($body !== null) {
            $this->walk($body, $blocks, $buffer, $level);
            $this->flush($blocks, $buffer, $level);
        }

        return ['blocks' => $blocks, 'facts' => $facts, 'links' => array_values($links), 'stylesheets' => $stylesheets, 'title' => $title];
    }

    /** @param list<Block> $blocks */
    private function walk(DOMNode $node, array &$blocks, string &$buffer, int &$level, int $depth = 0): void
    {
        foreach ($node->childNodes as $child) {
            if (count($blocks) >= 1500) {
                return;
            }

            if ($child->nodeType === XML_TEXT_NODE) {
                $buffer .= $child->nodeValue;

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            if (in_array($tag, self::SKIP_TAGS, true) || $child->getAttribute('aria-hidden') === 'true' || $depth > 60) {
                continue;
            }

            $isBlock = in_array($tag, self::BLOCK_TAGS, true);

            if ($isBlock) {
                $this->flush($blocks, $buffer, $level);

                if (preg_match('/^h([1-6])$/', $tag, $m) === 1) {
                    $level = (int) $m[1];
                } elseif ($tag === 'summary' || $tag === 'dt') {
                    $level = 4;
                }
            }

            $this->walk($child, $blocks, $buffer, $level, $depth + 1);

            if ($isBlock) {
                $this->flush($blocks, $buffer, $level);
                $level = 0;
            } else {
                $buffer .= ' ';
            }
        }
    }

    /** @param list<Block> $blocks */
    private function flush(array &$blocks, string &$buffer, int $level): void
    {
        $text = $this->clean($buffer);
        $buffer = '';

        if ($text !== '') {
            $blocks[] = new Block(mb_substr($text, 0, 600), $level);
        }
    }

    /** @return list<Fact> */
    private function structuredData(DOMXPath $xp, string $pageUrl): array
    {
        $facts = [];
        $nodes = [];

        foreach ($xp->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            $decoded = json_decode(substr($script->textContent, 0, 200000), true, 32);

            if (is_array($decoded)) {
                $this->collect($decoded, $nodes);
            }
        }

        foreach ($nodes as $node) {
            $types = array_map('strval', (array) ($node['@type'] ?? []));
            $business = array_filter($types, fn (string $t) => preg_match('/(Organization|LocalBusiness|ProfessionalService|Store|EntertainmentBusiness|Photograph|Florist|EventPlanner|CateringBusiness)/i', $t) === 1) !== [];
            $evidence = 'Structured data on '.$pageUrl;

            if ($business) {
                foreach (['name' => 'business.name', 'telephone' => 'business.phone', 'email' => 'business.email', 'description' => 'business.description'] as $key => $field) {
                    if (is_string($node[$key] ?? null) && trim($node[$key]) !== '') {
                        $facts[] = Fact::single($field, mb_substr($this->clean(preg_replace('/^mailto:/i', '', $node[$key]) ?? ''), 0, 500), Fact::HIGH, $evidence);
                    }
                }

                $address = $node['address'] ?? null;
                if (is_array($address)) {
                    $address = array_is_list($address) ? ($address[0] ?? []) : $address;
                    foreach (['streetAddress' => 'location.address', 'addressLocality' => 'location.city', 'addressRegion' => 'location.region', 'postalCode' => 'location.postal', 'addressCountry' => 'location.country'] as $key => $field) {
                        if (is_string($address[$key] ?? null) && trim($address[$key]) !== '') {
                            $facts[] = Fact::single($field, mb_substr($this->clean($address[$key]), 0, 150), Fact::HIGH, $evidence);
                        }
                    }
                }

                foreach ((array) ($node['areaServed'] ?? []) as $area) {
                    $name = is_string($area) ? $area : (is_array($area) ? ($area['name'] ?? null) : null);
                    if (is_string($name) && trim($name) !== '') {
                        $facts[] = new Fact('area', Fact::slug($name), ['text' => mb_substr($this->clean($name), 0, 80)], Fact::HIGH, $evidence);
                    }
                }

                foreach ((array) ($node['openingHoursSpecification'] ?? []) as $spec) {
                    if (! is_array($spec) || ! is_string($spec['opens'] ?? null) || ! is_string($spec['closes'] ?? null)) {
                        continue;
                    }
                    foreach ((array) ($spec['dayOfWeek'] ?? []) as $day) {
                        $day = strtolower(basename((string) $day));
                        if (in_array($day, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], true)
                            && preg_match('/^\d{2}:\d{2}/', $spec['opens']) === 1 && preg_match('/^\d{2}:\d{2}/', $spec['closes']) === 1) {
                            $facts[] = new Fact('hours', $day, ['open' => substr($spec['opens'], 0, 5), 'close' => substr($spec['closes'], 0, 5)], Fact::HIGH, $evidence);
                        }
                    }
                }

                $logo = $node['logo'] ?? null;
                $logo = is_array($logo) ? ($logo['url'] ?? null) : $logo;
                if (is_string($logo) && ($url = UrlResolver::resolve($pageUrl, $logo)) !== null) {
                    $facts[] = Fact::single('brand.logo', $url, Fact::HIGH, $evidence);
                }
            }

            if (in_array('FAQPage', $types, true)) {
                foreach ((array) ($node['mainEntity'] ?? []) as $item) {
                    $q = is_array($item) ? ($item['name'] ?? null) : null;
                    $a = is_array($item) ? ($item['acceptedAnswer']['text'] ?? null) : null;
                    if (is_string($q) && is_string($a) && trim($q) !== '' && trim(strip_tags($a)) !== '') {
                        $facts[] = new Fact('faq', Fact::slug($q), ['question' => mb_substr($this->clean($q), 0, 200), 'answer' => mb_substr($this->clean(strip_tags($a)), 0, 900)], Fact::HIGH, $evidence);
                    }
                }
            }

            if (in_array('Service', $types, true) && is_string($node['name'] ?? null)) {
                $facts[] = new Fact('service', Fact::slug($node['name']), ['name' => mb_substr($this->clean($node['name']), 0, 100)], Fact::HIGH, $evidence);
            }
        }

        return $facts;
    }

    /** @param list<array<string, mixed>> $nodes */
    private function collect(array $data, array &$nodes, int $depth = 0): void
    {
        if ($depth > 6 || count($nodes) >= 100) {
            return;
        }

        if (isset($data['@type'])) {
            $nodes[] = $data;
        }

        foreach ($data as $child) {
            if (is_array($child)) {
                $this->collect($child, $nodes, $depth + 1);
            }
        }
    }

    /** @return list<Fact> */
    private function meta(DOMXPath $xp, string $pageUrl): array
    {
        $facts = [];
        $siteName = $this->clean((string) $xp->evaluate('string(//meta[@property="og:site_name"]/@content)'));

        if ($siteName !== '' && mb_strlen($siteName) <= 80) {
            $facts[] = Fact::single('business.name', $siteName, Fact::MEDIUM, 'Site name on '.$pageUrl);
        }

        $description = $this->clean((string) $xp->evaluate('string(//meta[@name="description"]/@content)'));

        if ($description !== '' && parse_url($pageUrl, PHP_URL_PATH) === '/') {
            $facts[] = Fact::single('business.description', mb_substr($description, 0, 500), Fact::MEDIUM);
        }

        return $facts;
    }

    /** @return list<Fact> */
    private function socialsAndContactLinks(DOMXPath $xp, string $pageUrl): array
    {
        $facts = [];
        $networks = [
            'social.facebook' => '#^https?://(www\.)?facebook\.com/(?!sharer|share|plugins|dialog)[^?\#]{2,}#i',
            'social.instagram' => '#^https?://(www\.)?instagram\.com/(?!p/|share)[^?\#]{2,}#i',
            'social.google' => '#^https?://(g\.page/|maps\.app\.goo\.gl/|(www\.)?google\.[a-z.]+/maps/place/)#i',
        ];

        foreach ($xp->query('//a[@href]') ?: [] as $a) {
            $href = $a instanceof DOMElement ? trim($a->getAttribute('href')) : '';

            foreach ($networks as $field => $pattern) {
                if (preg_match($pattern, $href) === 1 && strlen($href) <= 500) {
                    $facts[] = Fact::single($field, $href, Fact::HIGH, 'Link on '.$pageUrl);
                }
            }

            if (stripos($href, 'mailto:') === 0) {
                $email = strtolower(trim(explode('?', substr($href, 7))[0]));
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $facts[] = Fact::single('business.email', $email, Fact::HIGH, 'Email link on '.$pageUrl);
                }
            }

            if (stripos($href, 'tel:') === 0) {
                $phone = trim(urldecode(substr($href, 4)));
                if (strlen((string) preg_replace('/\D/', '', $phone)) >= 7) {
                    $facts[] = Fact::single('business.phone', mb_substr($phone, 0, 40), Fact::HIGH, 'Phone link on '.$pageUrl);
                }
            }
        }

        return $facts;
    }

    /** @return list<Fact> */
    private function logoAndColors(DOMXPath $xp, string $pageUrl, string $html): array
    {
        $facts = [];
        $logo = $xp->query('//img[contains(translate(concat(@class," ",@id," ",@alt," ",@src),"LOGO","logo"),"logo")]/@src')->item(0);

        if ($logo !== null && ($url = UrlResolver::resolve($pageUrl, $logo->nodeValue ?? '')) !== null && ! str_starts_with($url, 'data:')) {
            $facts[] = Fact::single('brand.logo', $url, Fact::MEDIUM, 'Image marked as a logo on '.$pageUrl);
        }

        $theme = $this->clean((string) $xp->evaluate('string(//meta[@name="theme-color"]/@content)'));

        if (preg_match('/^#[0-9a-f]{6}$/i', $theme) === 1) {
            $facts[] = new Fact('brand.color', strtolower($theme), ['text' => strtolower($theme)], Fact::HIGH, 'Theme colour of '.$pageUrl);
        }

        return [...$facts, ...$this->colorsFromCss($html, 'Styles on '.$pageUrl)];
    }

    /** @return list<Fact> the most used saturated colours, never black, white or grey */
    public function colorsFromCss(string $css, string $evidence): array
    {
        preg_match_all('/#([0-9a-f]{6})\b/i', substr($css, 0, 300000), $m);
        $counts = [];

        foreach ($m[1] ?? [] as $hex) {
            $hex = strtolower($hex);
            [$r, $g, $b] = array_map('hexdec', str_split($hex, 2));

            if (max($r, $g, $b) - min($r, $g, $b) >= 40) {
                $counts['#'.$hex] = ($counts['#'.$hex] ?? 0) + 1;
            }
        }

        arsort($counts);
        $facts = [];

        foreach (array_slice(array_keys($counts), 0, 3) as $color) {
            $facts[] = new Fact('brand.color', $color, ['text' => $color], Fact::LOW, $evidence);
        }

        return $facts;
    }

    private function clean(string $value): string
    {
        return trim((string) preg_replace('/[\s\x{00a0}]+/u', ' ', $value));
    }
}
