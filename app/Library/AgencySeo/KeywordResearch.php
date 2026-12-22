<?php

namespace App\Library\AgencySeo;

use App\Library\Seo\SeoPhraseNormalizer;

/**
 * Keyword candidates from what the business really does and really serves: its own services crossed with its own cities.
 * No keyword data provider is connected for volume or difficulty, so those are reported as unavailable, never estimated.
 */
final class KeywordResearch
{
    public const MAX = 20;

    /**
     * @param  array<string, mixed>  $facts
     * @return list<array{phrase: string, group: string, page: ?string, position: ?int, tracked: bool, saved: bool}>
     */
    public static function candidates(array $facts): array
    {
        $cities = [];
        foreach ($facts['locations'] ?? [] as $location) {
            foreach (array_merge([$location['city']], $location['areas']) as $city) {
                if ($city !== null && trim($city) !== '') {
                    $cities[mb_strtolower(trim(explode(',', $city)[0]))] ??= trim(explode(',', $city)[0]);
                }
            }
        }
        $services = array_slice($facts['services'] ?? [], 0, 6);
        $saved = array_map(SeoPhraseNormalizer::normalize(...), $facts['rank']['phrases'] ?? []);
        $positions = [];
        foreach ($facts['rank']['keywords'] ?? [] as $k) {
            $positions[SeoPhraseNormalizer::normalize($k['phrase'])] = $k;
        }

        $out = [];
        $cities = array_values($cities);
        // Primary service in the home city first, then breadth across services, then across served cities.
        foreach ($cities as $c => $city) {
            foreach ($services as $s => $service) {
                $phrase = mb_strtolower(trim($service.' '.$city));
                if (mb_strlen($phrase) > 80 || SeoPhraseNormalizer::hasSearchOperator($phrase)) {
                    continue;
                }
                $key = SeoPhraseNormalizer::normalize($phrase);
                $tracked = $positions[$key] ?? null;
                $out[$key] ??= [
                    'phrase' => $phrase,
                    'group' => $s === 0 && $c === 0 ? 'Primary commercial' : ($c === 0 ? 'Service-specific' : ($s === 0 ? 'Location-specific' : 'Secondary commercial')),
                    'page' => self::pageFor($facts, $service, $city),
                    'position' => $tracked['position'] ?? null,
                    'tracked' => $tracked !== null,
                    'saved' => in_array($key, $saved, true),
                    'rank' => ($c === 0 ? 0 : 10) + $s + $c,
                ];
            }
        }
        usort($out, fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return array_map(function (array $k): array {
            unset($k['rank']);

            return $k;
        }, array_values($out));
    }

    /** The existing page that covers the service (and ideally the city), or null when there is none. */
    public static function pageFor(array $facts, string $service, ?string $city = null): ?string
    {
        $words = array_filter(preg_split('/\W+/u', mb_strtolower($service)), fn ($w) => mb_strlen($w) > 2 && ! in_array($w, ['and', 'the', 'for', 'rental', 'service', 'services'], true));
        if ($words === []) {
            return null;
        }
        $pages = [];
        foreach ($facts['website']['pages'] ?? [] as $p) {
            $pages[] = ['path' => '/'.($p['slug'] ?? ''), 'text' => mb_strtolower($p['title'].' '.$p['slug'].' '.$p['seo_title']), 'home' => $p['home']];
        }
        foreach ($facts['website']['static'] ?? [] as $site) {
            foreach ($site['pages'] as $p) {
                $pages[] = ['path' => '/'.$p['slug'], 'text' => mb_strtolower($p['slug'].' '.$p['title']), 'home' => $p['slug'] === ''];
            }
        }
        $matches = array_values(array_filter($pages, fn (array $p): bool => ! $p['home']
            && count(array_filter($words, fn ($w) => str_contains($p['text'], $w))) === count($words)));
        if ($city !== null) {
            foreach ($matches as $page) {
                if (str_contains($page['text'], mb_strtolower($city))) {
                    return $page['path'];
                }
            }
        }

        return $matches[0]['path'] ?? null;
    }
}
