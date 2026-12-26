<?php

namespace App\Library\AgencySeo;

use App\Library\AgencySeo\Content\ContentTypes;
use App\Library\AgencySeo\Gbp\ProfilePlanner;
use App\Models\Business;
use Illuminate\Support\Str;

/**
 * Facts in, task drafts out. Pure (no writes, no provider calls): the same facts always give the same drafts, which is
 * what lets an approval be re-checked against the current world just before it is executed.
 *
 * A draft: rule, subject, action (executor key), permission (matrix key), title, current, proposed, evidence[], payload,
 * blocked (needs a manual step / missing input), public, cost (micros per month), recurring, url (where a manual step is).
 */
final class Planner
{
    /** Google category wording each industry is expected to carry somewhere on its profile. */
    private const CATEGORY = [
        'photo_booth_service' => ['/photo\s*booth/i', 'Photo booth rental service'],
    ];

    private const GENERIC_TITLE = '/^\s*(home|homepage|welcome|index|untitled)?\s*$/i';

    /**
     * @param  array<string, mixed>  $f  ClientFacts::gather()
     * @param  array<string, mixed>  $links  route URLs for manual steps: google, keywords, citations, website, business, reviews
     * @param  array<string, mixed>|null  $package  RankPackage terms, or null
     * @return list<array<string, mixed>>
     */
    public function plan(Business $business, array $f, array $links = [], ?array $package = null): array
    {
        $tasks = [];
        $add = function (string $rule, string $action, string $permission, string $title, array $more = []) use (&$tasks): void {
            $tasks[] = $more + ['rule' => $rule, 'action' => $action, 'permission' => $permission, 'title' => Str::limit($title, 187),
                'subject' => '', 'current' => null, 'proposed' => null, 'evidence' => [], 'payload' => [], 'blocked' => false,
                'public' => false, 'cost' => 0, 'recurring' => false, 'url' => null, 'priority' => null, 'reason' => null];
        };

        $name = $f['business']['name'];
        $location = $f['locations'][0] ?? null;
        $city = $location['city'] ?? null;
        $place = $city ? $city.($location['region'] ? ', '.$location['region'] : '') : null;
        $service = $f['services'][0] ?? null;
        $mirror = $f['google']['mirror'] ?? null;

        // One consolidated onboarding checklist.
        $missing = array_values(array_filter([
            $service === null ? 'Services the business offers' : null,
            $city === null ? 'Business city or service area' : null,
            $f['business']['phone'] === null ? 'Business phone number' : null,
            $f['website']['type'] === 'none' ? 'Website address (or publish a MotionGrove website)' : null,
        ]));
        if ($missing !== []) {
            $add('DATA-MISSING', 'manual', 'website_audit', 'Add missing business information', [
                'blocked' => true, 'proposed' => $missing, 'evidence' => ['Not found in any MotionGrove record.'], 'url' => $links['business'] ?? null,
            ]);
        }

        // Google Business Profile.
        if (! $f['google']['connected'] || ! $f['google']['verified']) {
            $add('GBP-CONNECT', 'manual', 'gbp_audit', $f['google']['connected'] ? 'Finish Google verification'
                : ($f['google']['ever_connected'] ? 'Reconnect the Google Business Profile' : 'Connect the Google Business Profile'),
                ['blocked' => true, 'url' => $links['google'] ?? null]);
        }

        if ($mirror !== null && ($f['google']['audit'] ?? null) === null) {
            $categories = array_values(array_filter(array_merge([$mirror['primary_category_name'] ?? null], (array) ($mirror['additional_category_names'] ?? []))));
            $expected = self::CATEGORY[$f['business']['industry'] ?? ''] ?? null;
            if ($expected !== null && $categories !== [] && ! preg_match($expected[0], implode(' | ', $categories))) {
                $add('GBP-CATEGORY', 'manual_public', 'gbp_update', 'Check the Google profile categories', [
                    'subject' => 'category', 'current' => $categories, 'public' => true, 'url' => $mirror['maps_uri'] ?? ($links['google'] ?? null),
                    'proposed' => ['Keep "'.$categories[0].'" if it is the main business', 'Add "'.$expected[1].'" as a category'],
                    'evidence' => ['MotionGrove records this business as a photo booth service, and no profile category mentions photo booths.'],
                ]);
            }
            $profileSite = $this->host($mirror['website_uri'] ?? null);
            $ownSite = $this->host($f['website']['url']);
            if ($ownSite !== null && $profileSite !== $ownSite) {
                $add('GBP-WEBSITE', 'manual_public', 'gbp_update', 'Fix the website link on the Google profile', [
                    'subject' => 'website', 'public' => true, 'current' => $mirror['website_uri'] ?? '(empty)', 'proposed' => $f['website']['url'],
                    'evidence' => ['The website recorded for this business differs from the one on its Google profile.'],
                    'url' => $mirror['maps_uri'] ?? ($links['google'] ?? null),
                ]);
            }
        }
        ProfilePlanner::plan($f, $links, $add);
        if ($f['google']['connected'] && $f['services'] !== [] && ($f['google']['audit'] ?? null) === null) {
            $add('GBP-SERVICES', 'manual_public', 'gbp_update', 'Confirm the Google profile lists every real service', [
                'subject' => 'services', 'public' => true, 'proposed' => $f['services'], 'url' => $mirror['maps_uri'] ?? ($links['google'] ?? null),
                'evidence' => ['Services recorded on the business in MotionGrove. The connected Google data does not include the profile\'s service list, so compare by eye.'],
            ]);
        }

        // Drafted Google posts, photos and review replies from the publishing queue.
        foreach ($f['gbp_drafts'] as $item) {
            if ($item['kind'] === 'review_reply') {
                $stars = (int) $item['review_rating'];
                // Complaints and sensitive wording are put in front of a person, never answered by Autopilot.
                $reasons = \App\Library\GbpAutopilot\ReviewTriage::reasons($stars, (string) $item['review_excerpt']);
                if (($item['failure_reason'] ?? null) === 'possible_duplicate') {
                    $reasons[] = 'another review has the same text';
                }
                $add('REV-REPLY', 'gbp_item', 'review_reply', 'Reply to a '.$stars.'★ Google review', [
                    'subject' => $item['uid'], 'public' => true, 'priority' => $stars <= 3 || $reasons !== [] ? 'high' : null,
                    'current' => $item['review_excerpt'], 'proposed' => $item['body'], 'payload' => ['item' => $item['uid'], 'kind' => 'review_reply'],
                    'evidence' => array_merge(['New review read from the connected Google profile.'],
                        $reasons === [] ? [] : ['Read carefully before approving: '.implode(', ', $reasons).'.']),
                ]);
            } else {
                $topic = $item['topic_type'] ?? 'STANDARD';
                $event = $topic === 'STANDARD' ? [] : (array) json_decode((string) $item['event'], true);
                $add('GBP-POST', 'gbp_item', 'gbp_post', $item['kind'] === 'photo' ? 'Publish a website photo to Google'
                    : ($topic === 'STANDARD' ? 'Publish a Google post' : 'Publish a Google '.strtolower($topic).': '.($event['title'] ?? '')), [
                    'subject' => $item['uid'], 'public' => true, 'proposed' => $item['body'] ?? 'Photo from the published website',
                    'payload' => ['item' => $item['uid'], 'kind' => $item['kind'],
                        'fingerprint' => sha1(($item['website_asset_id'] ?? '').'|'.($item['cta_type'] ?? '').'|'.($item['cta_url'] ?? ''))],
                    'evidence' => $topic === 'STANDARD' ? ['Drafted from this business\'s own published website photos and service areas.']
                        : array_values(array_filter(['Entered by a person. Runs '.($event['start'] ?? '?').' to '.($event['end'] ?? '?').'.',
                            empty($event['coupon']) ? null : 'Coupon code: '.$event['coupon'], empty($event['terms']) ? null : 'Terms: '.$event['terms']])),
                ]);
            }
        }

        // Reviews.
        if ($f['reviews']['link'] === null) {
            $add('REV-LINK', 'manual', 'gbp_audit', 'Save the Google review link', ['blocked' => true, 'url' => $links['reviews'] ?? null]);
        } elseif (! $f['reviews']['auto']) {
            $add('REV-AUTO', 'review_policy', 'customer_messaging', 'Turn on review requests after every completed event', [
                'public' => true, 'current' => 'Off', 'proposed' => 'On: one text to every customer 12 hours after their event',
                'payload' => ['delay_hours' => 12],
                'evidence' => ['A review link is available.', 'Only consented, subscribed contacts are messaged; one request per contact per 90 days; no incentives and no filtering.'],
            ]);
        }

        // Ranking.
        if ($package !== null) {
            $blocked = isset($package['blocked']);
            $add('RANK-TRACK', 'rank_package', 'rank_tracking', 'Start tracking '.count($package['phrases']).' local searches', [
                'subject' => 'package', 'proposed' => $package['phrases'], 'payload' => $package, 'cost' => $package['monthly_micros'] ?? 0,
                'recurring' => true, 'blocked' => $blocked, 'evidence' => array_values(array_filter([
                    'Built from the business\'s own services and served cities. Search volume is not available: no keyword data provider is connected.',
                    $blocked ? $package['blocked'] : 'Checked every '.$package['days'].' days in '.$package['area'].'.',
                ])), 'url' => $blocked ? ($links['keywords'] ?? null) : null,
            ]);
        }
        foreach ($f['rank']['keywords'] as $k) {
            if ($k['previous'] !== null && ($k['checked'] && ($k['position'] === null || $k['position'] - $k['previous'] >= 3))) {
                $add('RANK-DROP', 'manual', 'keyword_research', '"'.$k['phrase'].'" dropped from #'.$k['previous'], [
                    'subject' => Str::limit($k['phrase'], 180, ''), 'blocked' => true, 'current' => '#'.$k['previous'],
                    'proposed' => $k['position'] === null ? 'Not found' : '#'.$k['position'], 'url' => $links['keywords'] ?? null,
                ]);
            } elseif ($k['position'] !== null && $k['position'] >= 4 && $k['position'] <= 10) {
                $add('RANK-NEAR', 'manual', 'keyword_research', '"'.$k['phrase'].'" is close to the top 3', [
                    'subject' => Str::limit($k['phrase'], 180, ''), 'blocked' => true, 'current' => '#'.$k['position'], 'url' => $links['keywords'] ?? null,
                ]);
            }
        }

        // Website.
        if ($f['website']['type'] === 'none') {
            $add('WEB-EXISTS', 'manual', 'website_audit', 'This business has no website', ['blocked' => true, 'url' => $links['website'] ?? null]);
        }
        if ($service !== null && $city !== null) {
            $this->builderPages($f, $service, $place, $city, $name, $add);
            $this->staticPages($f, $service, $place, $city, $name, $add);
        }
        foreach ($f['website']['static'] as $site) {
            if ($site['broken_links'] !== []) {
                $add('WEB-TECH', 'manual', 'website_audit', 'Fix broken internal links', ['subject' => $site['site'].':links', 'blocked' => true,
                    'current' => array_slice($site['broken_links'], 0, 8), 'evidence' => ['Found in the built site sites/'.$site['site'].'/site.']]);
            }
            $noAlt = array_values(array_map(fn ($p) => '/'.$p['slug'].' ('.$p['images_missing_alt'].')', array_filter($site['pages'], fn ($p) => $p['images_missing_alt'] > 0)));
            if ($noAlt !== []) {
                $add('WEB-ALT', 'manual', 'website_audit', 'Describe images that have no alt text', ['subject' => $site['site'], 'blocked' => true, 'current' => array_slice($noAlt, 0, 8)]);
            }
            $home = collect($site['pages'])->firstWhere('slug', '');
            if ($home !== null && ! $home['local_schema']) {
                $add('WEB-SCHEMA', 'manual', 'website_audit', 'Add LocalBusiness structured data', ['subject' => $site['site'], 'blocked' => true]);
            }
        }
        if ($f['website']['type'] === 'builder' && $f['website']['images_missing_alt'] > 0) {
            $add('WEB-ALT', 'manual', 'website_audit', 'Describe '.$f['website']['images_missing_alt'].' images that have no alt text', ['blocked' => true, 'url' => $links['website'] ?? null]);
        }
        if ($f['website']['type'] === 'external' && ($f['website']['crawl']['critical'] ?? 0) + ($f['website']['crawl']['warnings'] ?? 0) > 0) {
            $rules = [];
            foreach ($f['website']['crawl']['rules'] as $rule => $n) {
                $rules[] = Str::headline((string) $rule).' ('.$n.')';
            }
            $add('WEB-TECH', 'manual', 'website_audit', 'Fix website problems found by the last crawl', ['subject' => 'external', 'blocked' => true,
                'current' => array_slice($rules, 0, 10), 'evidence' => ['External website: MotionGrove can read it but cannot edit it.'], 'url' => $links['website'] ?? null]);
        }

        // Services with no page of their own (when the calendar has not drafted one).
        $drafted = array_column(array_filter($f['contents'] ?? [], fn ($c) => $c['type'] === 'service_page'), 'title');
        if ($f['website']['pages'] !== [] || array_filter($f['website']['static'], fn ($s) => $s['pages'] !== [])) {
            foreach (array_slice($f['services'], 0, 8) as $s) {
                if (KeywordResearch::pageFor($f, $s) === null && ! array_filter($drafted, fn ($t) => str_starts_with($t, $s.' in '))) {
                    $add('WEB-PAGE', 'manual_public', 'website_publish', 'Create a page for '.$s, ['subject' => Str::limit($s, 180, ''), 'public' => true,
                        'proposed' => ['Page: '.$s.($city ? ' in '.$city : ''), 'What the service includes, in your own words', 'Photos and one or two real events', 'How to check availability', 'Link it from the home page'],
                        'evidence' => ['No existing page covers this recorded service.'], 'url' => $links['website'] ?? null]);
                }
            }
        }

        foreach ($f['article_drafts'] as $article) {
            $add('CONT-ARTICLE', 'article', 'article_publish', 'Publish article: '.$article['title'], ['subject' => $article['uid'], 'public' => true,
                'proposed' => $article['title'], 'payload' => ['article' => $article['uid'], 'fingerprint' => $article['fingerprint']], 'evidence' => ['Draft written by the Content Autopilot, not yet published.']]);
        }

        // Calendar drafts.
        foreach ($f['contents'] ?? [] as $c) {
            [$label, $rule, $permission] = ContentTypes::ALL[$c['type']];
            $on = substr((string) $c['scheduled_for'], 0, 10);
            $add($rule, 'content', $permission, $label.': '.$c['title'], [
                'subject' => $c['uid'], 'public' => true, 'proposed' => $c['body'],
                'payload' => ['content' => $c['uid'], 'type' => $c['type'], 'on' => $on, 'field' => $c['type'] === 'gbp_post' ? 'content_post' : 'content_page',
                    'fingerprint' => sha1($c['title'].'|'.($c['meta'] ?? ''))],
                'evidence' => [$c['source'] === 'ai' ? 'Written by AI from recorded business facts, then checked for unsupported claims.' : 'Built from recorded business facts (no AI cost).',
                    'Calendar date: '.$on.'.'],
            ]);
        }

        // Weak areas seen in the map grid scans.
        foreach ($f['geo_weak'] ?? [] as $weak) {
            $add('GEO-WEAK', 'manual', 'keyword_research', 'Weak map visibility '.$weak['direction'].' for "'.$weak['keyword'].'"', [
                'subject' => Str::limit($weak['keyword'].':'.$weak['direction'], 180, ''), 'blocked' => true, 'url' => $links['website'] ?? null,
                'current' => $weak['visible'].' of '.$weak['points'].' points in the top 3',
                'proposed' => ['Publish real work from towns to the '.$weak['direction'].' (photos with the town named)', 'Ask customers from that side for honest reviews, the same way as everyone else', 'Do not add a fake address or keywords to the business name'],
                'evidence' => ['From the map grid scan of '.$weak['date'].'. Distance from the business limits map results, so not every area can be won.'],
            ]);
        }

        if (($f['citations_wrong'] ?? 0) > 0) {
            $add('CIT-NAP', 'manual_public', 'citation_submit', 'Correct '.$f['citations_wrong'].' directory '.Str::plural('listing', $f['citations_wrong']), [
                'subject' => 'citations', 'public' => true, 'url' => $links['citations'] ?? null,
                'proposed' => array_values(array_filter([$name, $location['address'] ?? null, $place, $f['business']['phone'], $f['website']['url']])),
                'evidence' => ['Listings marked "needs correction" in Citations.'],
            ]);
        }

        return $tasks;
    }

    private function builderPages(array $f, string $service, string $place, string $city, string $name, \Closure $add): void
    {
        foreach (array_slice($f['website']['pages'], 0, 30) as $page) {
            if ($page['noindex']) {
                continue;
            }
            $subjectName = $page['home'] ? $service : $page['title'];
            $current = (string) $page['seo_title'];
            $mentions = stripos($current, $city) !== false;
            if (preg_match(self::GENERIC_TITLE, $current) || ($page['home'] && ! $mentions)) {
                $title = $this->title($subjectName, $place, $city, $name);
                if ($title !== $current) {
                    $add('WEB-TITLE', 'website_meta', 'website_publish', 'Improve the '.($page['home'] ? 'home page' : '"'.$page['title'].'"').' search title', [
                        'subject' => $page['uid'], 'public' => true, 'current' => $current ?: '(none: Google sees "'.$page['title'].'")', 'proposed' => $title,
                        'payload' => ['page' => $page['uid'], 'field' => 'seo_title', 'path' => '/'.$page['slug']],
                        'evidence' => ['Service and city from the business record.'],
                    ]);
                }
            }
            if (trim((string) $page['meta_description']) === '') {
                $add('WEB-META', 'website_meta', 'website_publish', 'Write the '.($page['home'] ? 'home page' : '"'.$page['title'].'"').' search description', [
                    'subject' => $page['uid'], 'public' => true, 'current' => '(none)', 'proposed' => $this->description($subjectName, $place, $name),
                    'payload' => ['page' => $page['uid'], 'field' => 'meta_description', 'path' => '/'.$page['slug']],
                    'evidence' => ['The published page has no description.'],
                ]);
            }
        }
    }

    private function staticPages(array $f, string $service, string $place, string $city, string $name, \Closure $add): void
    {
        foreach ($f['website']['static'] as $site) {
            foreach ($site['pages'] as $page) {
                if ($page['noindex'] || str_starts_with($page['slug'], '404')) {
                    continue;
                }
                $slug = $page['slug'] === '' ? 'home' : $page['slug'];
                $subjectName = $page['slug'] === '' ? $service : Str::headline(basename($page['slug']));
                $base = ['subject' => $site['site'].':'.$slug, 'public' => true, 'payload' => ['site' => $site['site'], 'slug' => $slug],
                    'evidence' => ['Read from the built page sites/'.$site['site'].'/site/'.$page['slug'].'.']];
                if (preg_match(self::GENERIC_TITLE, $page['title']) || $page['title'] === '' || ($page['slug'] === '' && stripos($page['title'], $city) === false)) {
                    $more = $base;
                    $more['payload']['field'] = 'title';
                    $more['current'] = $page['title'] ?: '(none)';
                    $more['proposed'] = $this->title($subjectName, $place, $city, $name);
                    $add('WEB-TITLE', ($site['hosted'] ?? false) ? 'site_meta' : 'static_patch', 'website_publish', 'Improve the '.($page['slug'] === '' ? 'home page' : '/'.$page['slug']).' search title', $more);
                }
                if ($page['meta_description'] === '') {
                    $more = $base;
                    $more['payload']['field'] = 'description';
                    $more['current'] = '(none)';
                    $more['proposed'] = $this->description($subjectName, $place, $name);
                    $add('WEB-META', ($site['hosted'] ?? false) ? 'site_meta' : 'static_patch', 'website_publish', 'Write the /'.$page['slug'].' search description', $more);
                }
                if ($page['h1'] !== 1) {
                    $add('WEB-H1', 'manual', 'website_audit', 'Give /'.$page['slug'].' exactly one main heading', ['subject' => $site['site'].':'.$slug, 'blocked' => true, 'current' => (int) $page['h1'].' H1 headings']);
                }
            }
        }
    }

    public function title(string $subject, string $place, string $city, string $name): string
    {
        foreach (["$subject in $place | $name", "$subject in $city | $name", "$subject in $place", "$subject in $city"] as $candidate) {
            if (mb_strlen($candidate) <= 70) {
                return $candidate;
            }
        }

        return mb_substr("$subject in $city", 0, 70);
    }

    public function description(string $subject, string $place, string $name): string
    {
        $text = "$subject from $name in $place. See what is included and check availability for your date.";

        return mb_strlen($text) <= 160 ? $text : mb_substr("$subject from $name in $place.", 0, 160);
    }

    private function host(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);

        return $host ? preg_replace('/^www\./', '', strtolower($host)) : null;
    }
}
