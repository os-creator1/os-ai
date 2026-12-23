<?php

namespace App\Library\AgencySeo;

use App\Library\SiteLeads\StaticSiteHosts;

/**
 * Reads a hosted static site's BUILT pages (sites/<key>/site). It never edits them, and it says nothing about what is
 * indexed or deployed elsewhere. Corrections go to content/_seo_overrides.json, which the site's build.py applies on top
 * of the authored copy, so a rebuild keeps them.
 */
class StaticSiteAnalyzer
{
    public const MAX_PAGES = 150;

    public function root(string $site): string
    {
        return StaticSiteHosts::sitesRoot().'/'.$site;
    }

    /** @return array{site: string, available: bool, pages: list<array<string, mixed>>, broken_links: list<string>} */
    public function analyze(string $site): array
    {
        $result = ['site' => $site, 'available' => false, 'pages' => [], 'broken_links' => []];

        if (preg_match('/^[a-z0-9_-]+$/D', $site) !== 1 || ! is_dir($dir = $this->root($site).'/site')) {
            return $result;
        }

        $result['available'] = true;
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isLink() && $file->isFile() && $file->getFilename() === 'index.html' && $file->getSize() <= 2_000_000) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        // What visitors see: approved changes are applied, and pages that exist only as approved changes are included.
        $changes = \App\Library\AgencySeo\Sites\SiteOverlay::published($site);
        $virtual = $changes->where('kind', 'page')->keyBy(fn ($c) => $dir.$c->path.'/index.html');
        $files = array_values(array_unique(array_merge($files, $virtual->keys()->all())));

        foreach (array_slice($files, 0, self::MAX_PAGES) as $path) {
            $doc = new \DOMDocument;
            $relative = trim(str_replace('\\', '/', substr(dirname($path), strlen($dir))), '/');
            $html = isset($virtual[$path])
                ? (string) \App\Library\AgencySeo\Sites\SiteOverlay::page((string) file_get_contents($dir.'/index.html'), $virtual[$path], '')
                : (string) file_get_contents($path);
            $html = \App\Library\AgencySeo\Sites\SiteOverlay::apply($html, '/'.$relative, $changes);
            if ($html === '' || ! @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NONET)) {
                continue;
            }
            $x = new \DOMXPath($doc);
            // Relative links start at the document's <base> when it has one, as a browser resolves them.
            $from = $relative;
            if (($base = (string) parse_url(trim($x->evaluate('string(//base/@href)')), PHP_URL_PATH)) !== '') {
                $base = str_starts_with($base, '/') ? $base : '/'.ltrim($relative.'/'.$base, '/');
                $from = trim(substr($base, 0, strrpos($base, '/') + 1), '/');
            }

            $result['pages'][] = [
                'slug' => $relative,
                'title' => trim($x->evaluate('string(//title)')),
                'meta_description' => trim($x->evaluate('string(//meta[@name="description"]/@content)')),
                'h1' => $x->evaluate('count(//h1)') + 0,
                'canonical' => trim($x->evaluate('string(//link[@rel="canonical"]/@href)')),
                'noindex' => str_contains(strtolower($x->evaluate('string(//meta[@name="robots"]/@content)')), 'noindex'),
                'images_missing_alt' => (int) $x->evaluate('count(//img[not(@alt)])'),
                'local_schema' => str_contains($html, 'LocalBusiness') || str_contains($html, 'ProfessionalService'),
                // Where this page links inside the site, as site-relative paths.
                'links' => array_values(array_unique(array_filter(array_map(function (\DOMElement $a) use ($from): ?string {
                    $href = explode('#', explode('?', (string) $a->getAttribute('href'))[0])[0];
                    if ($href === '' || str_starts_with($href, '//') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $href)) {
                        return null;
                    }
                    $parts = str_starts_with($href, '/') || $from === '' ? [] : explode('/', $from);
                    foreach (explode('/', trim($href, '/')) as $part) {
                        if ($part === '..') {
                            array_pop($parts);
                        } elseif ($part !== '.' && $part !== '' && $part !== 'index.html') {
                            $parts[] = $part;
                        }
                    }

                    return '/'.implode('/', $parts);
                }, iterator_to_array($x->query('//body//a[@href]')))))),
            ];

            foreach ($x->query('//a[@href]') as $a) {
                $href = (string) $a->getAttribute('href');
                if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, '//') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $href)) {
                    continue;
                }
                $target = explode('#', explode('?', $href)[0])[0];
                if ($target === '') {
                    continue;
                }
                $base = str_starts_with($target, '/') ? $dir.$target : rtrim($dir.'/'.$from, '/').'/'.$target;
                if (! is_file($base) && ! is_file(rtrim($base, '/').'/index.html') && ! isset($virtual[rtrim($base, '/').'/index.html'])) {
                    $result['broken_links'][] = '/'.$relative.' → '.$href;
                }
            }
        }

        $result['broken_links'] = array_values(array_unique(array_slice($result['broken_links'], 0, 25)));

        return $result;
    }
}
