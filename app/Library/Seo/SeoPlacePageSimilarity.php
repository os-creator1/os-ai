<?php

namespace App\Library\Seo;

use App\Library\Seo\Audit\SeoAuditPageFacts;

/**
 * Finds AREA pages that say the same thing once the place names are set aside — the "swap the city name" pattern Google's
 * spam policies call doorway pages. Typical source: a site moved from another builder, or an owner who duplicated one area
 * page for every town.
 *
 * Measure: word three-word sequences (shingles) after every area page's place name is removed from every area page's text,
 * compared with Jaccard similarity. Two pages at or above THRESHOLD are near duplicates. Pages with fewer than MIN_WORDS
 * words are not judged (too little text to say anything honest).
 *
 * Pure: page facts in, matches out. No database, no AI, no network.
 */
final class SeoPlacePageSimilarity
{
    public const THRESHOLD = 0.80;

    public const MIN_WORDS = 40;

    /**
     * @param  list<SeoAuditPageFacts>  $pages
     * @return array<string, array{similar_to: int, similarity_percent: int}> keyed by page key; only pages with a match
     */
    public static function nearDuplicates(array $pages): array
    {
        $places = array_values(array_filter($pages, fn (SeoAuditPageFacts $p): bool => $p->placeName !== null && $p->bodyText !== null));

        if (count($places) < 2) {
            return [];
        }

        $names = [];
        foreach ($places as $page) {
            $name = self::normalize((string) $page->placeName);
            if ($name !== '') {
                $names[$name] = true;
            }
        }
        // Longest first, so "North York" is removed before "York".
        $names = array_keys($names);
        usort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $shingles = [];
        foreach ($places as $page) {
            $words = self::words((string) $page->bodyText, $names);

            if (count($words) >= self::MIN_WORDS) {
                $shingles[$page->key] = self::shingles($words);
            }
        }

        $keys = array_keys($shingles);
        $best = [];
        $counts = [];

        for ($i = 0, $n = count($keys); $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $score = self::jaccard($shingles[$keys[$i]], $shingles[$keys[$j]]);

                if ($score < self::THRESHOLD) {
                    continue;
                }

                foreach ([$keys[$i], $keys[$j]] as $key) {
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $best[$key] = max($best[$key] ?? 0.0, $score);
                }
            }
        }

        $out = [];
        foreach ($counts as $key => $count) {
            $out[(string) $key] = ['similar_to' => $count, 'similarity_percent' => (int) floor($best[$key] * 100)];
        }

        return $out;
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($text)) ?? '');
    }

    /** @return list<string> */
    private static function words(string $text, array $placeNames): array
    {
        $text = ' '.self::normalize($text).' ';

        foreach ($placeNames as $name) {
            $text = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/u', ' ', $text) ?? $text;
        }

        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m);

        return $m[0];
    }

    /** @return array<string, true> */
    private static function shingles(array $words): array
    {
        $set = [];
        for ($i = 0, $n = count($words) - 2; $i < $n; $i++) {
            $set[$words[$i].' '.$words[$i + 1].' '.$words[$i + 2]] = true;
        }

        return $set;
    }

    private static function jaccard(array $a, array $b): float
    {
        $union = count($a + $b);

        return $union === 0 ? 0.0 : count(array_intersect_key($a, $b)) / $union;
    }
}
