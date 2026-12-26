<?php

namespace App\Library\AgencySeo\Content;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\KeywordResearch;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\PostGuard;
use App\Library\GbpAutopilot\Seasons;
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
    public function prepare(Workspace $agency, Business $business, int $relationshipId, bool $googlePostsOnly = false): int
    {
        $f = $this->facts->gather($business);
        $options = GbpSettings::options((int) $agency->id, (int) $business->id);
        $f['gbp_options'] = $options;
        $f['timezone'] = $business->timezone;
        $recent = AgencySeoContent::query()->where('business_id', $business->id)->where('type', 'gbp_post')
            ->where('scheduled_for', '>=', now()->subDays(self::NO_REPEAT_DAYS)->toDateString())->pluck('body')->all();
        $created = 0;
        $posts = app(\App\Library\AgencySeo\AgencySeoContext::class)->decision((int) $agency->id, (int) $business->id, 'post_preparation')
            !== \App\Library\AgencySeo\Permissions::DISABLED;
        $postsOnly = $googlePostsOnly || $relationshipId === 0; // self-managed: see SelfManaged
        foreach (self::slots($f) as $spec) {
            if (($postsOnly && $spec['type'] !== 'gbp_post') || ($spec['type'] === 'gbp_post' && ! $posts)) {
                continue;
            }
            if (AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->where('slot_key', $spec['key'])->exists()) {
                continue;
            }
            if ($spec['type'] === 'article') {
                [$spec, $text] = self::article($f, $spec, AgencySeoContent::query()->where('business_id', $business->id)->pluck('title')->all());
                if ($text === null) {
                    continue; // every subject has been written; repeating one would be duplicate content
                }
            } elseif ($spec['type'] === 'gbp_post') {
                [$spec, $text] = self::post($f, $spec, $recent);
                if ($text === null) {
                    continue; // nothing left to say that is not a repeat: add a template or a photo
                }
                $recent[] = $text['body'];
            } else {
                $text = ContentTemplates::write($f, $spec);
            }
            $content = null;
            try {
                app(\App\Library\AgencySeo\AgencySeoContext::class)->whileServing((int) $business->id, (int) $agency->id,
                    function () use (&$content, $agency, $business, $relationshipId, $spec, $text): void {
                        $content = AgencySeoContent::query()->create(['agency_workspace_id' => $agency->id, 'business_id' => $business->id, 'relationship_id' => $relationshipId,
                    'type' => $spec['type'], 'slot_key' => $spec['key'], 'title' => mb_substr($text['title'], 0, 190), 'body' => $text['body'],
                    'meta' => ['service' => $spec['service'], 'city' => $spec['city'], 'asset_id' => $spec['photo']['id'] ?? null,
                        'slug' => self::key($spec['type'] === 'location_page' ? $spec['service'].' '.$spec['city'] : ($spec['type'] === 'article' ? $text['title'] : $spec['service'])),
                        'target' => $spec['target'] ?? null],
                    'scheduled_for' => $spec['date'], 'source' => 'template']);
                    });
                if ($content === null) {
                    break; // the client is no longer being served
                }
                $created++;
                $this->writer->improve($agency, $business, $content, $f);
            } catch (UniqueConstraintViolationException) {
                // Another worker made it.
            }
        }

        return $created;
    }

    /**
     * One post for a chosen date, on request. Returns the one already planned for that date, or null when there is no
     * service and town to write about or every wording would repeat a recent post.
     */
    public function postOn(Workspace $agency, Business $business, int $relationshipId, Carbon $date): ?AgencySeoContent
    {
        $planned = fn () => AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('type', 'gbp_post')->whereDate('scheduled_for', $date->toDateString())->first();
        if (($existing = $planned()) !== null) {
            return $existing;
        }
        $f = $this->facts->gather($business);
        $f['gbp_options'] = GbpSettings::options((int) $agency->id, (int) $business->id);
        $f['timezone'] = $business->timezone;
        $city = $f['locations'][0]['city'] ?? null;
        $services = array_values($f['services']);
        if ($city === null || $services === []) {
            return null;
        }
        $week = intdiv((int) $date->timestamp, 604800);
        $photos = $f['photos'] ?? [];
        [$spec, $text] = self::post($f, ['type' => 'gbp_post', 'key' => 'gbp_post:'.$date->toDateString(), 'service' => $services[$week % count($services)],
            'city' => $city, 'date' => $date->toDateString(), 'angle' => $week % 4, 'photo' => $photos === [] ? null : $photos[$week % count($photos)]],
            AgencySeoContent::query()->where('business_id', $business->id)->where('type', 'gbp_post')
                ->where('scheduled_for', '>=', now()->subDays(self::NO_REPEAT_DAYS)->toDateString())->pluck('body')->all());
        if ($text === null) {
            return null;
        }
        try {
            return AgencySeoContent::query()->create(['agency_workspace_id' => $agency->id, 'business_id' => $business->id, 'relationship_id' => $relationshipId,
                'type' => 'gbp_post', 'slot_key' => $spec['key'], 'title' => mb_substr($text['title'], 0, 190), 'body' => $text['body'],
                'meta' => ['service' => $spec['service'], 'city' => $city, 'asset_id' => $spec['photo']['id'] ?? null, 'slug' => self::key($spec['service']), 'target' => null],
                'scheduled_for' => $spec['date'], 'source' => 'template']);
        } catch (UniqueConstraintViolationException) {
            return $planned();
        }
    }

    /** A post may not closely repeat one scheduled in this window. */
    public const NO_REPEAT_DAYS = 56;

    /**
     * The first wording (approved template or built-in angle, then service) that does not repeat a recent post.
     *
     * @param  list<string>  $recent
     * @return array{0: array<string, mixed>, 1: ?array{title: string, body: string}}
     */
    public static function post(array $f, array $spec, array $recent): array
    {
        $templates = array_values(array_filter((array) ($f['gbp_options']['post_templates'] ?? []), fn ($t) => trim((string) $t) !== ''));
        $services = array_values($f['services']);
        $season = Seasons::upcoming(Carbon::parse($spec['date']), (string) ($f['locations'][0]['country'] ?? ''));
        $first = max(0, (int) array_search($spec['service'], $services, true));
        $choices = $templates === [] ? 4 : count($templates);
        for ($s = 0; $s < count($services); $s++) {
            for ($k = 0; $k < $choices; $k++) {
                $try = ['service' => $services[($first + $s) % count($services)], 'angle' => ((int) $spec['angle'] + $k) % $choices] + $spec;
                $text = $templates === [] ? ContentTemplates::write($f, $try) : ContentTemplates::approved($templates[$try['angle']], $f, $try);
                if ($season !== null && $templates === []) {
                    $text['body'] = 'Making plans around '.$season.'? '.$text['body'];
                }
                if (PostGuard::problems($text['body']) === [] && ! PostGuard::repeats($text['body'], $recent)) {
                    return [$try, $text];
                }
            }
        }

        return [$spec, null];
    }

    /**
     * The first subject (rotating by month and service) that has not been written for this business yet.
     *
     * @param  list<string>  $written  titles
     * @return array{0: array<string, mixed>, 1: ?array{title: string, body: string}}
     */
    private static function article(array $f, array $spec, array $written): array
    {
        $services = array_values($f['services']);
        $date = Carbon::parse($spec['date']);
        $month = $date->year * 12 + $date->month;
        $angles = ContentTemplates::ANGLES;
        for ($k = 0, $all = count($angles) * count($services); $k < $all; $k++) {
            $spec['angle'] = $angles[($month * 2 + (int) substr($spec['key'], -1) + $k) % count($angles)];
            $spec['service'] = $services[($month + (int) substr($spec['key'], -1) + intdiv($k, count($angles))) % count($services)];
            $text = ContentTemplates::write($f, $spec);
            if (! in_array(mb_substr($text['title'], 0, 190), $written, true)) {
                return [$spec, $text];
            }
        }

        return [$spec, null];
    }

    /** A URL-safe identity; names in other alphabets have no ASCII form, so they are fingerprinted instead. */
    private static function key(string $name): string
    {
        return \Illuminate\Support\Str::slug($name) ?: substr(sha1(mb_strtolower($name)), 0, 12);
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
            if (stripos($p['slug'], self::key($town)) !== false) {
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
        // "Today" is the business's own date.
        $today ??= Carbon::parse(now((string) (($f['timezone'] ?? null) ?: 'UTC'))->toDateString());
        $city = $f['locations'][0]['city'] ?? null;
        $services = array_values($f['services']);
        if ($city === null || $services === []) {
            return [];
        }
        $slots = [];
        $add = function (string $type, string $key, string $service, Carbon $date, array $more = []) use (&$slots, $city): void {
            $slots[] = $more + ['type' => $type, 'key' => mb_substr($type.':'.$key, 0, 80), 'service' => $service, 'city' => $city, 'date' => $date->toDateString(), 'photo' => null, 'angle' => null, 'target' => null, 'evidence' => []];
        };

        // Google posts: the chosen weekday (Tuesday unless changed) in every week of the window, rotating services and
        // real photos; extra posts per week fall two days apart.
        $weekday = max(0, min(6, (int) ($f['gbp_options']['post_weekday'] ?? Carbon::TUESDAY)));
        $perWeek = max(1, min(3, (int) ($f['gbp_options']['posts_per_week'] ?? 1)));
        $every = max(1, min(4, (int) ($f['gbp_options']['post_every_weeks'] ?? 1)));
        // The business's own posting days, when chosen, replace the weekday and the per-week count.
        $days = array_values(array_slice((array) ($f['gbp_options']['post_days'] ?? []), 0, 3));
        $day = $today->copy()->next($days === [] ? $weekday : Carbon::MONDAY);
        if ($days !== []) {
            $day->subWeek();
        }
        $last = $today->copy()->addDays(self::DAYS);
        while ($day->lte($last)) {
            // Counted from a fixed point, not the ISO week, which restarts in January and would repeat an angle.
            $week = intdiv((int) $day->timestamp, 604800);
            $photos = $f['photos'] ?? [];
            $dates = $days === [] ? array_map(fn (int $i): Carbon => $day->copy()->addDays(2 * $i), range(0, $perWeek - 1))
                : collect($days)->map(fn (int $d): Carbon => $day->copy()->addDays(($d + 6) % 7))->sort()->values()->all();
            foreach ($week % $every === 0 ? $dates : [] as $i => $date) {
                if ($date->lte($today) || $date->gt($last)) {
                    continue;
                }
                $n = intdiv($week, $every) + $i;
                $add('gbp_post', $day->format('o-W').($i === 0 ? '' : '-'.($i + 1)), $services[$n % count($services)], $date,
                    ['angle' => ($n + intdiv($n, 4)) % 4, 'photo' => $photos === [] ? null : $photos[$n % count($photos)]]);
            }
            $day->addWeek();
        }

        // Two articles a month. The slot is the calendar month, so each month gets its own pair and a re-run adds nothing;
        // which subject fills it is chosen when it is drafted (article()).
        if (($f['website']['type'] ?? 'none') !== 'none') {
            foreach ([8, 22] as $i => $offset) {
                $date = $today->copy()->addDays($offset);
                $add('article', $date->format('Y-m').':'.$i, $services[0], $date, ['angle' => $i]);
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
            $key = self::key($service);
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
                $add('location_page', self::key($town), $services[0], $today->copy()->addDays(15 + 7 * $locationPages++), ['city' => $town, 'evidence' => array_slice($evidence, 0, 4)]);
            }
        }

        return $slots;
    }
}
