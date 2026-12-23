<?php

namespace App\Library\AgencySeo\Gbp;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Turns the stored profile audit into recommendations. Pure. A value is only proposed when MotionGrove holds it as a
 * recorded fact; anything Google cannot be told through its API, or that could trigger re-verification or suspension,
 * is a manual step that says why.
 */
final class ProfilePlanner
{
    public const DESCRIPTION_MAX = 750;

    private const DAYS = ['monday' => 'MONDAY', 'tuesday' => 'TUESDAY', 'wednesday' => 'WEDNESDAY', 'thursday' => 'THURSDAY', 'friday' => 'FRIDAY', 'saturday' => 'SATURDAY', 'sunday' => 'SUNDAY'];

    /**
     * @param  array<string, mixed>  $f  ClientFacts::gather()
     * @param  \Closure  $add  Planner's task collector
     */
    public static function plan(array $f, array $links, \Closure $add): void
    {
        $audit = $f['google']['audit'] ?? null;
        if ($audit === null) {
            return;
        }
        $p = (array) $audit['profile'];
        $maps = $p['metadata']['mapsUri'] ?? ($links['google'] ?? null);
        $change = fn (string $field, mixed $expected, mixed $value): array => ['location_id' => $audit['location_id'], 'field' => $field, 'value' => $value, 'expected' => self::fingerprint($expected)];
        $from = 'Read from the connected Google profile on '.Carbon::parse($audit['fetched_at'])->format('M j').'.';

        // Description.
        $description = trim((string) ($p['profile']['description'] ?? ''));
        if (mb_strlen($description) < 250 && ($draft = self::description($f)) !== null && mb_strlen($draft) > mb_strlen($description)) {
            $add('GBP-DESCRIPTION', 'gbp_profile', 'gbp_update', $description === '' ? 'Add a business description to Google' : 'Expand the Google business description', [
                'subject' => 'description', 'public' => true, 'current' => $description === '' ? '(none)' : $description, 'proposed' => $draft,
                'payload' => $change('gbp_description', $p['profile']['description'] ?? null, $draft), 'evidence' => [$from, 'Built only from recorded services, areas and the business description.'],
            ]);
        }

        // Website and phone.
        $site = $f['website']['url'] ?? null;
        $current = (string) ($p['websiteUri'] ?? '');
        if ($site !== null && self::host($site) !== null && self::host($current) !== self::host($site)) {
            $add('GBP-WEBSITE', 'gbp_profile', 'gbp_update', 'Fix the website link on the Google profile', [
                'subject' => 'website', 'public' => true, 'current' => $current ?: '(empty)', 'proposed' => $site,
                'payload' => $change('websiteUri', $p['websiteUri'] ?? null, $site),
                'evidence' => [$from, 'It differs from the website recorded for this business.'],
            ]);
        }
        $phone = $f['business']['phone'] ?? null;
        $listed = (string) ($p['phoneNumbers']['primaryPhone'] ?? '');
        if ($phone !== null && self::digits($phone) !== '' && ! str_ends_with(self::digits($listed), substr(self::digits($phone), -10))) {
            $add('GBP-PHONE', 'gbp_profile', 'gbp_update', 'Make the phone number on Google match the business', [
                'subject' => 'phone', 'public' => true, 'current' => $listed ?: '(empty)', 'proposed' => $phone,
                'payload' => $change('phone', $p['phoneNumbers'] ?? null, $phone),
                'evidence' => [$from, 'It differs from the phone number recorded for this business. Approve only if the recorded number is the real one.'],
            ]);
        }

        // Hours: only hours a person has verified are ever sent.
        $hours = self::periods($f['locations'][0]['hours'] ?? null);
        if ($hours !== [] && ($f['locations'][0]['hours_verified'] ?? false) && self::fingerprint($p['regularHours']['periods'] ?? []) !== self::fingerprint($hours)) {
            $add('GBP-HOURS', 'gbp_profile', 'gbp_update', ($p['regularHours'] ?? null) === null ? 'Add opening hours to Google' : 'Update the opening hours on Google', [
                'subject' => 'hours', 'public' => true, 'current' => self::readable($p['regularHours']['periods'] ?? []), 'proposed' => self::readable($hours),
                'payload' => $change('hours', $p['regularHours'] ?? null, $hours), 'evidence' => [$from, 'These are the verified hours recorded for this business.'],
            ]);
        } elseif (($p['regularHours'] ?? null) === null) {
            $add('GBP-HOURS', 'manual', 'gbp_audit', 'Record the real opening hours', ['subject' => 'hours-missing', 'blocked' => true,
                'url' => $links['business'] ?? null, 'evidence' => [$from, 'Google has no hours, and MotionGrove has no verified hours to send. Hours are never guessed.']]);
        }
        $upcoming = self::nextHoliday();
        $special = array_map(fn ($s) => sprintf('%04d-%02d-%02d', $s['startDate']['year'] ?? 0, $s['startDate']['month'] ?? 0, $s['startDate']['day'] ?? 0), $p['specialHours']['specialHourPeriods'] ?? []);
        if ($upcoming !== null && ($p['regularHours'] ?? null) !== null && ! in_array($upcoming[1], $special, true)) {
            $add('GBP-SPECIAL-HOURS', 'manual_public', 'gbp_update', 'Confirm holiday hours for '.$upcoming[0], ['subject' => $upcoming[1], 'public' => true, 'url' => $maps,
                'evidence' => [$from, 'No special hours are set for '.$upcoming[0].' ('.$upcoming[1].'). Only the business knows whether it is open.']]);
        }

        // Services: add missing recorded services as free-form items, keeping everything already there.
        $category = $p['categories']['primaryCategory']['name'] ?? null;
        $items = (array) ($p['serviceItems'] ?? []);
        $known = mb_strtolower(implode(' | ', array_map(fn ($i) => $i['freeFormServiceItem']['label']['displayName'] ?? str_replace(['job_type_id:', '_'], ['', ' '], $i['structuredServiceItem']['serviceTypeId'] ?? ''), $items)));
        $missing = array_values(array_filter($f['services'], fn (string $s): bool => ! str_contains($known, mb_strtolower($s))));
        if ($category !== null && $missing !== []) {
            $add('GBP-SERVICES', 'gbp_profile', 'gbp_update', 'Add '.count($missing).' real '.Str::plural('service', count($missing)).' to the Google profile', [
                'subject' => 'services', 'public' => true, 'current' => count($items).' services listed', 'proposed' => $missing,
                'payload' => $change('services', $p['serviceItems'] ?? null, array_map(fn (string $s): string => mb_substr($s, 0, 140), $missing)),
                'evidence' => [$from, 'These services are recorded in MotionGrove but not listed on the profile.'],
            ]);
        }

        // Additional category the industry is expected to carry.
        $categories = array_values(array_filter(array_merge([$p['categories']['primaryCategory']['displayName'] ?? null], array_column((array) ($p['categories']['additionalCategories'] ?? []), 'displayName'))));
        if (($f['business']['industry'] ?? '') === 'photo_booth_service' && $categories !== [] && ! preg_match('/photo\s*booth/i', implode('|', $categories))) {
            $add('GBP-CATEGORY', 'gbp_profile', 'gbp_update', 'Add a photo booth category to the Google profile', [
                'subject' => 'category', 'public' => true, 'current' => $categories, 'proposed' => 'Photo booth rental service (as an additional category)',
                'payload' => $change('category', $p['categories'] ?? null, 'Photo booth rental service'),
                'evidence' => [$from, 'The business is recorded as a photo booth service. The primary category is not changed.'],
            ]);
        }

        // Appointment link.
        if ($audit['action_links'] !== null && $site !== null && ! array_filter($audit['action_links'], fn ($l) => ($l['placeActionType'] ?? '') === 'APPOINTMENT')) {
            $add('GBP-APPOINTMENT', 'gbp_profile', 'gbp_update', 'Add a booking link to the Google profile', [
                'subject' => 'appointment', 'public' => true, 'current' => '(none)', 'proposed' => $site,
                'payload' => $change('appointment', [], $site), 'evidence' => [$from, 'The profile has no appointment link.'],
            ]);
        }

        // Service area: the API needs Google place IDs for each area, which MotionGrove does not hold.
        $areas = $f['locations'][0]['areas'] ?? [];
        if ($areas !== [] && empty($p['serviceArea']['places']['placeInfos'])) {
            $add('GBP-AREAS', 'manual_public', 'gbp_update', 'Add service areas to the Google profile', ['subject' => 'areas', 'public' => true, 'proposed' => $areas, 'url' => $maps,
                'evidence' => [$from, 'Google\'s API requires a Google place ID for every service area, so add these in the profile editor.']]);
        }

        // Photos and review activity.
        if ($audit['media'] !== null) {
            $newest = $audit['media']['newest'] ?? null;
            if ($audit['media']['count'] < 10 || ($newest !== null && Carbon::parse($newest)->lt(now()->subDays(60)))) {
                $add('GBP-PHOTOS', 'manual', 'gbp_audit', 'Add fresh real photos to the Google profile', ['subject' => 'photos', 'blocked' => true,
                    'current' => $audit['media']['count'].' photos'.($newest ? ', newest '.Carbon::parse($newest)->format('M j, Y') : ''), 'url' => $links['website'] ?? null,
                    'evidence' => [$from, 'Upload real event photos to the website gallery; MotionGrove drafts them for publishing to Google. Stock or other businesses\' photos are never used.']]);
            }
        }

        // Possible duplicates and consistency.
        $placeId = (string) ($p['metadata']['placeId'] ?? '');
        $title = self::plain((string) ($p['title'] ?? ''));
        $twins = array_values(array_filter((array) ($audit['similar'] ?? []), fn ($g) => $title !== '' && ($g['place_id'] ?? '') !== '' && $g['place_id'] !== $placeId && self::plain($g['title']) === $title));
        if (! empty($p['metadata']['duplicateLocation']) || $twins !== []) {
            $add('GBP-DUPLICATE', 'manual_public', 'gbp_update', 'Check a possible duplicate Google listing', ['subject' => 'duplicate', 'public' => true, 'url' => $maps,
                'current' => array_map(fn ($g) => trim($g['title'].' — '.$g['address'], ' —'), array_slice($twins, 0, 5)),
                'evidence' => [$from, 'Google does not allow removing or merging listings through the API. If it is the same business, report the duplicate on Google Maps.']]);
        }
        if ($title !== '' && self::plain($f['business']['name']) !== '' && $title !== self::plain($f['business']['name'])) {
            $add('DATA-CONSISTENCY', 'manual', 'gbp_audit', 'Business name differs between Google and MotionGrove', ['subject' => 'name', 'blocked' => true,
                'current' => 'Google: '.$p['title'].' · MotionGrove: '.$f['business']['name'], 'url' => $links['business'] ?? null,
                'evidence' => [$from, 'Names are never changed automatically: the Google name must match real-world signage and adding keywords breaks Google\'s rules.']]);
        }
    }

    /** A stable fingerprint of a Google field, to notice that someone changed it since it was approved. */
    public static function fingerprint(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort): mixed {
            if (! is_array($v)) {
                return $v;
            }
            ksort($v);

            return array_map($sort, $v);
        };

        return sha1((string) json_encode($sort($value === null || $value === [] ? null : $value)));
    }

    /** @return list<array<string, mixed>> Business Information TimePeriods from the stored weekly hours */
    public static function periods(?array $hours): array
    {
        $out = [];
        foreach (self::DAYS as $key => $day) {
            foreach ((array) ($hours[$key] ?? []) as $period) {
                $open = $period['open'] ?? $period['start'] ?? null;
                $close = $period['close'] ?? $period['end'] ?? null;
                if (preg_match('/^(\d{2}):(\d{2})$/', (string) $open, $o) && preg_match('/^(\d{2}):(\d{2})$/', (string) $close, $c)) {
                    $out[] = ['openDay' => $day, 'openTime' => array_filter(['hours' => (int) $o[1], 'minutes' => (int) $o[2]]),
                        'closeDay' => $day, 'closeTime' => array_filter(['hours' => (int) $c[1], 'minutes' => (int) $c[2]])];
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function readable(array $periods): array
    {
        $time = fn (array $t): string => sprintf('%02d:%02d', $t['hours'] ?? 0, $t['minutes'] ?? 0);

        return $periods === [] ? ['(none)'] : array_map(fn (array $p): string => ucfirst(strtolower($p['openDay'])).' '.$time($p['openTime'] ?? []).'–'.$time($p['closeTime'] ?? []), $periods);
    }

    private static function description(array $f): ?string
    {
        $name = $f['business']['name'];
        $city = $f['locations'][0]['city'] ?? null;
        if ($f['services'] === [] || $city === null) {
            return null;
        }
        $parts = [trim((string) ($f['business']['description'] ?? ''))];
        $parts[] = $name.' offers '.self::list($f['services']).' in '.$city.'.';
        $areas = array_values(array_diff($f['locations'][0]['areas'] ?? [], [$city]));
        if ($areas !== []) {
            $parts[] = 'We also serve '.self::list(array_slice($areas, 0, 6)).'.';
        }
        $text = trim(implode(' ', array_filter($parts)));
        // Google rejects links in descriptions.
        $text = trim((string) preg_replace('#\b(https?://|www\.)\S+#i', '', $text));

        return mb_substr($text, 0, self::DESCRIPTION_MAX);
    }

    private static function list(array $items): string
    {
        $items = array_slice(array_values($items), 0, 6);
        $last = array_pop($items);

        return $items === [] ? $last : implode(', ', $items).' and '.$last;
    }

    /** @return array{0: string, 1: string}|null the next major US holiday within 45 days */
    private static function nextHoliday(): ?array
    {
        $year = (int) now()->year;
        $days = [];
        foreach ([$year, $year + 1] as $y) {
            $days += [
                "$y-01-01" => "New Year's Day", Carbon::parse("last monday of may $y")->toDateString() => 'Memorial Day', "$y-07-04" => 'Independence Day',
                Carbon::parse("first monday of september $y")->toDateString() => 'Labor Day', Carbon::parse("fourth thursday of november $y")->toDateString() => 'Thanksgiving',
                "$y-12-25" => 'Christmas Day',
            ];
        }
        ksort($days);
        foreach ($days as $date => $name) {
            if ($date >= now()->toDateString() && $date <= now()->addDays(45)->toDateString()) {
                return [$name, $date];
            }
        }

        return null;
    }

    private static function host(?string $url): ?string
    {
        $host = $url ? parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST) : null;

        return $host ? preg_replace('/^www\./', '', strtolower($host)) : null;
    }

    private static function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    private static function plain(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($value)));
    }
}
