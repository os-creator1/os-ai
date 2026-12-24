<?php

namespace App\Library\Website\Domains;

use App\Models\WebsiteDomain;
use App\Models\WebsiteRevision;

/**
 * A read-only walk of a live custom domain over public HTTPS: every published page (status, canonical, the analytics
 * block), every image/stylesheet/script and form frame those pages name, robots.txt, sitemap.xml and the www redirect.
 * It submits nothing and runs no JavaScript.
 */
final class LiveDomainCheck
{
    public function __construct(private readonly HttpsProbe $https) {}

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

        $robots = $this->https->fetch($origin.'/robots.txt');

        if ($robots === null || ! str_contains($robots['body'], 'Sitemap: '.$origin.'/sitemap.xml')) {
            $failures[] = "{$origin}/robots.txt does not name the sitemap (check the nginx robots.txt rule for this domain)";
        }

        $sitemap = $this->https->fetch($origin.'/sitemap.xml');

        if ($sitemap === null || $sitemap['status'] !== 200 || ! str_contains($sitemap['body'], '<loc>'.$origin.'/</loc>')) {
            $failures[] = "{$origin}/sitemap.xml is missing or does not list the home page";
        }

        $www = $this->https->fetch('https://www.'.$domain->domain.'/');

        if ($www === null || ! in_array($www['status'], [301, 308], true) || rtrim($www['location'], '/') !== $origin) {
            $failures[] = "https://www.{$domain->domain}/ does not redirect to {$origin}/";
        }

        return ['pages' => count($pages), 'files' => count($files), 'form_pages' => $formPages, 'failures' => $failures];
    }
}
