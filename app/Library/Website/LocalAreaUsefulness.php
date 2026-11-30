<?php

namespace App\Library\Website;

use App\Library\Website\Setup\ServiceAreaDetails;
use Illuminate\Support\Str;

/**
 * Would a dedicated page for this service area tell a visitor anything a list entry does not?
 *
 * A page that differs from its siblings only by the place name is a doorway page (Google's spam policies), and a business's
 * city appearing in a "Serving <city>" heading is not local relevance. So a service area gets its own page only when the
 * OWNER has confirmed something specific to that place that the generator can state without inventing anything:
 *
 *   venues     venues in or near it the business has actually worked at (a short list the owner typed or ticked);
 *   logistics  how serving it really works (travel time or fee policy, load-in or parking realities, lead time);
 *   photos     event photographs taken there (website gallery assets the owner attributed to it).
 *
 * One confirmed fact is enough to say something real; zero is not. Anything else stays a line in the "Areas we serve" list,
 * visible and crawlable, and the owner is told exactly what to add to earn a page. The business's own base city never gets a
 * second page competing with the homepage for the same search.
 *
 * Pure: no queries, no AI, no network.
 */
final class LocalAreaUsefulness
{
    public const VENUES = 'venues';
    public const LOGISTICS = 'logistics';
    public const PHOTOS = 'photos';
    /** The owner wrote the page's own content (headline, introduction, sections ...): a distinct page of their making, never a doorway page. */
    public const PAGE = 'page';

    private const MAX_VENUES = 8;
    public const MAX_PHOTOS = 6;

    /**
     * An area entry as the owner's list carries it: a bare name, or a name with the local facts they confirmed.
     *
     * @return array{name: string, details: array{venues?: array<int, string>, logistics?: string, photos?: array<int, string>}}|null
     */
    public static function normalize(mixed $entry): ?array
    {
        $name = trim((string) (is_array($entry) ? ($entry['name'] ?? '') : $entry));

        if ($name === '') {
            return null;
        }

        $details = is_array($entry) && is_array($entry['details'] ?? null) ? $entry['details'] : [];
        $clean = [];

        $venues = array_values(array_unique(array_filter(array_map(fn ($venue) => self::text($venue, 120), (array) ($details[self::VENUES] ?? [])))));
        $venues = array_values(array_filter($venues, fn (string $venue) => ! self::isExample($venue)));
        if ($venues !== []) {
            $clean[self::VENUES] = array_slice($venues, 0, self::MAX_VENUES);
        }

        $logistics = self::text($details[self::LOGISTICS] ?? null, 600);
        if ($logistics !== null && self::isExample($logistics)) {
            $logistics = null;
        }
        if ($logistics !== null) {
            $clean[self::LOGISTICS] = $logistics;
        }

        $photos = array_values(array_unique(array_filter(array_map(fn ($uid) => is_string($uid) && preg_match('/^[0-9a-f-]{36}$/i', $uid) === 1 ? $uid : null, (array) ($details[self::PHOTOS] ?? [])))));
        if ($photos !== []) {
            $clean[self::PHOTOS] = array_slice($photos, 0, self::MAX_PHOTOS);
        }

        if (($details[self::PAGE] ?? false) === true) {
            $clean[self::PAGE] = true;
        }

        return ['name' => $name, 'details' => $clean];
    }

    /**
     * @param  array{name: string, details: array<string, mixed>}  $area  see normalize()
     * @return array{qualifies: bool, signals: array<int, string>, reason: string}
     */
    public static function assess(array $area, ?string $baseCity, ?string $baseRegion = null): array
    {
        // Content the owner wrote for this very page makes it a page of their own — including their base city, whose page is
        // then the owner's deliberate choice rather than a second copy of the homepage.
        if (($area['details'][self::PAGE] ?? false) === true) {
            return ['qualifies' => true, 'signals' => [self::PAGE], 'reason' => 'You wrote this page\'s own content, so it gets its own page.'];
        }

        if (self::isBasePlace($area['name'], $baseCity, $baseRegion)) {
            return [
                'qualifies' => false,
                'signals' => [],
                'reason' => 'This is your base city, so your home page already targets it. A second page would compete with it; it stays in your areas list.',
            ];
        }

        $signals = array_keys(array_intersect_key($area['details'], array_flip([self::VENUES, self::LOGISTICS, self::PHOTOS])));

        if ($signals === []) {
            return [
                'qualifies' => false,
                'signals' => [],
                'reason' => 'Listed in "Areas we serve" with no page of its own: a page that differs only by the city name would be a doorway page. Add a venue you have worked in ' . $area['name'] . ', how serving it works (travel, load-in, lead time) or an event photo from there, and it can become a page.',
            ];
        }

        return ['qualifies' => true, 'signals' => $signals, 'reason' => 'You confirmed local details for this area (' . implode(', ', $signals) . ').'];
    }

    /**
     * Whether an area is the business's own base market. The city must match exactly (case, spacing and punctuation ignored;
     * "Kansas City" is not "Kansas City North"); when BOTH sides name a region it must match too, so Kansas City, KS is a
     * different place from a Kansas City, MO base. When either side names no region (an older value) the same city name is
     * treated as the base: certainty about a different state is never invented.
     */
    private static function isBasePlace(string $areaName, ?string $baseCity, ?string $baseRegion): bool
    {
        if ($baseCity === null || Str::slug($baseCity) === '') {
            return false;
        }

        [$baseCityKey, $baseRegionKey] = GuidedGeneration\GuidedGenerationCommitService::placeParts($baseCity . ($baseRegion !== null && trim($baseRegion) !== '' ? ', ' . $baseRegion : ''));
        [$areaCityKey, $areaRegionKey] = GuidedGeneration\GuidedGenerationCommitService::placeParts($areaName);

        if ($baseCityKey !== $areaCityKey && $baseCityKey !== Str::slug($areaName)) {
            return false;
        }

        return $baseRegionKey === null || $areaRegionKey === null || $baseRegionKey === $areaRegionKey;
    }

    /** A suggestion the form shows as a placeholder is never a confirmed fact, even if it is submitted back verbatim. */
    private static function isExample(string $text): bool
    {
        $norm = fn (string $value) => Str::lower(trim(preg_replace('/\s+/u', ' ', preg_replace('/^e\.g\.\s*/i', '', $value)) ?? ''));
        $text = $norm($text);

        foreach (ServiceAreaDetails::EXAMPLES as $example) {
            foreach (preg_split('/\R/u', $example) as $line) {
                if ($text === $norm($line)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? '');

        return $clean === '' ? null : Str::limit($clean, $max, '');
    }
}
