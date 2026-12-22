<?php

namespace App\Library\AgencySeo\Content;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\KeywordResearch;
use App\Models\AgencySeoContent;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Keeps a rolling 30 days of drafts for one client: four Google posts, two articles, and the pages the site is missing
 * or could improve. One draft per slot, ever: a rejected or edited draft is never regenerated. Drafting is free; paid
 * AI rewriting is a separate, authorized step (AiWriter). Nothing here publishes anything.
 */
final class ContentCalendar
{
    public const DAYS = 30;

    public function __construct(private readonly ClientFacts $facts, private readonly AiWriter $writer) {}

    /** @return int drafts created */
    public function prepare(Workspace $agency, Business $business, int $relationshipId): int
    {
        $f = $this->facts->gather($business);
        $created = 0;
        foreach (self::slots($f) as $spec) {
            if (AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->where('slot_key', $spec['key'])->exists()) {
                continue;
            }
            $text = ContentTemplates::write($f, $spec);
            try {
                $content = AgencySeoContent::query()->create(['agency_workspace_id' => $agency->id, 'business_id' => $business->id, 'relationship_id' => $relationshipId,
                    'type' => $spec['type'], 'slot_key' => $spec['key'], 'title' => mb_substr($text['title'], 0, 190), 'body' => $text['body'],
                    'meta' => ['service' => $spec['service'], 'city' => $spec['city'], 'asset_id' => $spec['photo']['id'] ?? null,
                        'slug' => \Illuminate\Support\Str::slug($spec['type'] === 'location_page' ? $spec['service'].' '.$spec['city'] : ($spec['type'] === 'article' ? $text['title'] : $spec['service'])),
                        'target' => $spec['target'] ?? null],
                    'scheduled_for' => $spec['date'], 'source' => 'template']);
                $created++;
                $this->writer->improve($agency, $business, $content, $f);
            } catch (UniqueConstraintViolationException) {
                // Another worker made it.
            }
        }

        return $created;
    }

    private static function homeLinksTo(array $f, string $path): bool
    {
        foreach ($f['website']['static'] ?? [] as $site) {
            foreach ($site['pages'] as $page) {
                if ($page['slug'] === '' && in_array('/'.trim($path, '/'), $page['links'] ?? [], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function hasTownPage(array $f, string $town): bool
    {
        $pages = $f['website']['pages'] ?? [];
        foreach ($f['website']['static'] ?? [] as $site) {
            $pages = array_merge($pages, $site['pages']);
        }
        foreach ($pages as $p) {
            if (stripos($p['slug'], \Illuminate\Support\Str::slug($town)) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which drafts should exist now. Pure.
     *
     * @return list<array<string, mixed>>
     */
    public static function slots(array $f, ?Carbon $today = null): array
    {
        $today ??= now()->startOfDay();
        $city = $f['locations'][0]['city'] ?? null;
        $services = array_values($f['services']);
        if ($city === null || $services === []) {
            return [];
        }
        $slots = [];
        $add = function (string $type, string $key, string $service, Carbon $date, array $more = []) use (&$slots, $city): void {
            $slots[] = $more + ['type' => $type, 'key' => mb_substr($type.':'.$key, 0, 80), 'service' => $service, 'city' => $city, 'date' => $date->toDateString(), 'photo' => null, 'angle' => null, 'target' => null, 'evidence' => []];
        };

        // Google posts: every Tuesday in the window, rotating services and real photos.
        $day = $today->copy()->next(Carbon::TUESDAY);
        while ($day->lte($today->copy()->addDays(self::DAYS))) {
            // Counted from a fixed point, not the ISO week, which restarts in January and would repeat an angle.
            $week = intdiv((int) $day->timestamp, 604800);
            $photos = $f['photos'] ?? [];
            $add('gbp_post', $day->format('o-W'), $services[$week % count($services)], $day->copy(), ['angle' => ($week + intdiv($week, 4)) % 4, 'photo' => $photos === [] ? null : $photos[$week % count($photos)]]);
            $day->addWeek();
        }

        // Two articles a month, alternating topic and service.
        if (($f['website']['type'] ?? 'none') !== 'none') {
            $month = (int) $today->month;
            foreach ([['how', 8], ['cost', 22]] as $i => [$angle, $offset]) {
                $service = $services[($month + $i) % count($services)];
                $add('article', $angle.':'.\Illuminate\Support\Str::slug($service), $service, $today->copy()->addDays($offset), ['angle' => $angle]);
            }
        }

        $pages = ($f['website']['pages'] ?? []) !== [] || array_filter($f['website']['static'] ?? [], fn ($s) => $s['pages'] !== []);
        if (! $pages) {
            return $slots;
        }
        // Services without a page get one; services with a page get FAQs, booking details and a link to it.
        $n = 0;
        foreach (array_slice($services, 0, 6) as $service) {
            $page = KeywordResearch::pageFor($f, $service);
            $key = \Illuminate\Support\Str::slug($service);
            if ($page === null) {
                $add('service_page', $key, $service, $today->copy()->addDays(3 + 4 * $n++));
            } elseif ($n < 6) {
                $add('faq', $key, $service, $today->copy()->addDays(5 + 4 * $n), ['target' => $page]);
                $add('page_section', $key, $service, $today->copy()->addDays(12 + 4 * $n), ['target' => $page]);
                if ($page !== '/' && ! self::homeLinksTo($f, $page)) {
                    $add('internal_link', $key, $service, $today->copy()->addDays(7 + 4 * $n), ['target' => '/', 'link_to' => $page]);
                }
                $n++;
            }
        }

        // A location page only where the business has two or more described photos from that town: never a city-swapped copy.
        $locationPages = 0;
        foreach (array_slice($f['locations'][0]['areas'] ?? [], 0, 20) as $area) {
            $town = trim(explode(',', $area)[0]);
            if ($town === '' || strcasecmp($town, $city) === 0 || $locationPages >= 2) {
                continue;
            }
            $evidence = array_values(array_filter($f['photos'] ?? [], fn ($p) => preg_match('/\b'.preg_quote($town, '/').'\b/i', $p['alt']) === 1));
            if (count($evidence) >= 2 && ! self::hasTownPage($f, $town)) {
                $add('location_page', \Illuminate\Support\Str::slug($town), $services[0], $today->copy()->addDays(15 + 7 * $locationPages++), ['city' => $town, 'evidence' => array_slice($evidence, 0, 4)]);
            }
        }

        return $slots;
    }
}
