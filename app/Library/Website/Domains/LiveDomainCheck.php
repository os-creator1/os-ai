<?php

namespace App\Library\Website\Domains;

use App\Library\Website\Blog\WebsiteBlogRenderer;
use App\Library\Website\Blog\WebsiteBlogSurface;
use App\Library\Website\Seo\WebsiteCrawlFiles;
use App\Models\WebsiteDomain;
use App\Models\WebsiteRevision;

/**
 * A read-only walk of a live custom domain over public HTTPS: every published page (status, canonical, the analytics
 * block), every image/stylesheet/script and form frame those pages name, robots.txt, sitemap.xml and the www redirect.
 * It submits nothing and runs no JavaScript.
 */
final class LiveDomainCheck
{
    public function __construct(private readonly HttpsProbe $https, private readonly WebsiteBlogRenderer $blog) {}

    /** @return array{pages: int, files: int, form_pages: int, failures: list<string>} */
    public function run(WebsiteDomain $domain): array
    {
        $snapshot = WebsiteRevision::find($domain->website->published_revision_id)?->snapshot;
        $origin = 'https://'.$domain->domain;
        $failures = [];
        $files = [];
        $formPages = 0;
        $pages = (array) ($snapshot['pages'] ?? []);

        if ($pages === []) {
            return ['pages' => 0, 'files' => 0, 'form_pages' => 0, 'failures' => ['The website has no published pages.']];
        }

        foreach ($pages as $page) {
            $url = $origin.(! empty($page['is_home']) ? '/' : '/'.$page['slug']);
            $response = $this->https->fetch($url);

            if ($response === null || $response['status'] !== 200) {
                $failures[] = "{$url}: ".($response === null ? 'no trusted HTTPS response' : 'HTTP '.$response['status']);

                continue;
            }

            $html = $response['body'];

            if (! str_contains($html, '<link rel="canonical" href="'.$url.'">')) {
                $failures[] = "{$url}: canonical URL is missing or different";
            }

            if (! str_contains($html, 'id="mg-analytics-config"')) {
                $failures[] = "{$url}: analytics block is missing";
            }

            if (preg_match('/<form[^>]+method="POST"/i', $html) === 1) {
                $formPages++;

                if (preg_match('/name="_token" value="[^"]+"/', $html) !== 1) {
                    $failures[] = "{$url}: the form has no security token, submissions would fail";
                }
            } elseif (str_contains($html, 'data-deployment-uid')) {
                $formPages++;
            }

            preg_match_all('/<(?:img|script|iframe|source)\b[^>]*?\ssrc="([^"]+)"|<link\b[^>]*?rel="stylesheet"[^>]*?href="([^"]+)"/i', $html, $matches);

            foreach (array_merge($matches[1], $matches[2]) as $reference) {
                $reference = html_entity_decode($reference, ENT_QUOTES | ENT_HTML5);

                if ($reference === '' || str_starts_with($reference, 'data:')) {
                    continue;
                }

                $files[str_starts_with($reference, '/') && ! str_starts_with($reference, '//') ? $origin.$reference : $reference] = $url;
            }
        }

        foreach ($files as $file => $seenOn) {
            if (! str_starts_with($file, 'https://')) {
                $failures[] = "{$file} (on {$seenOn}): not an HTTPS address";

                continue;
            }

            $response = $this->https->fetch($file);

            if ($response === null || $response['status'] !== 200) {
                $failures[] = "{$file} (on {$seenOn}): ".($response === null ? 'no response' : 'HTTP '.$response['status']);
            }
        }

        // The same list the site itself builds from: pages hidden from search are rightly absent, and with nothing
        // indexable there is no sitemap and no Sitemap line at all.
        $expected = WebsiteCrawlFiles::indexableUrls(
            $domain->domain,
            $snapshot,
            $this->blog->sitemapUrls($domain->website, WebsiteBlogSurface::custom($domain->website, $domain->domain)),
        );
        $robots = $this->https->fetch($origin.'/robots.txt');
        $sitemapLine = 'Sitemap: '.$origin.'/sitemap.xml';

        if ($robots === null || $robots['status'] !== 200 || str_contains($robots['body'], $sitemapLine) !== ($expected !== [])) {
            $failures[] = "{$origin}/robots.txt is not the website's own (check the nginx robots.txt rule for this domain)";
        }

        $sitemap = $this->https->fetch($origin.'/sitemap.xml');
        $listed = fn (string $url) => str_contains($sitemap['body'], '<loc>'.htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>');

        if ($expected === []) {
            if ($sitemap === null || $sitemap['status'] !== 404) {
                $failures[] = "{$origin}/sitemap.xml should not exist: no page is open to search engines";
            }
        } elseif ($sitemap === null || $sitemap['status'] !== 200 || ! collect($expected)->every($listed)) {
            $failures[] = "{$origin}/sitemap.xml is missing or does not list every indexable page";
        }

        $www = $this->https->fetch('https://www.'.$domain->domain.'/');

        if ($www === null || ! in_array($www['status'], [301, 308], true) || rtrim($www['location'], '/') !== $origin) {
            $failures[] = "https://www.{$domain->domain}/ does not redirect to {$origin}/";
        }

        return ['pages' => count($pages), 'files' => count($files), 'form_pages' => $formPages, 'failures' => $failures];
    }
}
