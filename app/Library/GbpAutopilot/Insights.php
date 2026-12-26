<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\GeoTrends;
use App\Models\AgencySeoClientSetting;
use App\Models\AgencySeoCompetitor;
use App\Models\Business;
use App\Models\Workspace;

/**
 * What can be said about one client's profile from stored facts: the last profile read and the last paid map scans.
 * Read-only: no provider is called, nothing is scraped, and what is not known is reported as unknown, not as zero.
 */
final class Insights
{
    public function __construct(private readonly ClientFacts $facts) {}

    /** @return list<array{label: string, ok: ?bool, note: string}> */
    public function completeness(Business $business): array
    {
        $audit = ProfileAudit::latest((int) $business->id);
        if ($audit === null) {
            return [];
        }
        $p = (array) $audit['profile'];
        $categories = (array) ($p['categories'] ?? []);
        $media = $audit['media'] ?? null;
        $facts = $this->facts->gather($business);
        $listed = (string) preg_replace('/\D/', '', (string) ($p['phoneNumbers']['primaryPhone'] ?? ''));
        $recorded = (string) preg_replace('/\D/', '', (string) $business->phone);
        $site = (string) ($facts['website']['url'] ?? '');
        $host = fn (string $url): string => preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));

        $item = fn (string $label, ?bool $ok, string $note = ''): array => ['label' => $label, 'ok' => $ok, 'note' => $note];

        return [
            $item('Business name matches the business', ($p['title'] ?? '') === '' ? null : mb_strtolower(trim($p['title'])) === mb_strtolower(trim((string) $business->name)),
                'Google: '.($p['title'] ?? 'not returned')),
            $item('Primary category set', ! empty($categories['primaryCategory']), (string) ($categories['primaryCategory']['displayName'] ?? '')),
            $item('Additional categories', ! empty($categories['additionalCategories']), implode(', ', array_column((array) ($categories['additionalCategories'] ?? []), 'displayName'))),
            $item('Description (250+ characters)', mb_strlen((string) ($p['profile']['description'] ?? '')) >= 250),
            $item('Services listed', ! empty($p['serviceItems']), count((array) ($p['serviceItems'] ?? [])).' listed'),
            $item('Opening hours', ! empty($p['regularHours']['periods'])),
            $item('Phone matches', $recorded === '' || $listed === '' ? null : str_ends_with($listed, substr($recorded, -10))),
            $item('Website matches', $site === '' || empty($p['websiteUri']) ? null : $host($site) === $host((string) $p['websiteUri']), (string) ($p['websiteUri'] ?? 'none')),
            $item('Booking link', ($audit['action_links'] ?? null) === null ? null : (bool) array_filter($audit['action_links'], fn ($l) => ($l['placeActionType'] ?? '') === 'APPOINTMENT')),
            $item('At least 10 photos', $media === null ? null : $media['count'] >= 10, $media === null ? 'Photo list not returned' : $media['count'].' photos'),
        ];
    }

    /** @return list<string> photo kinds the profile does not yet show */
    public function missingPhotoCategories(Business $business): array
    {
        $present = ProfileAudit::latest((int) $business->id)['media']['categories'] ?? null;

        return $present === null ? [] : array_values(array_diff_key(MediaRights::CATEGORIES, array_flip($present + []), ['ADDITIONAL' => 1]));
    }

    /** @return list<string> yes/no attributes Google offers this profile that are not filled in */
    public function unsetAttributes(Business $business): array
    {
        $attributes = ProfileAudit::latest((int) $business->id)['attributes'] ?? null;

        return $attributes === null ? [] : array_values(array_map(fn (array $a): string => (string) $a['label'],
            array_filter((array) $attributes['available'], fn (array $a): bool => ! in_array($a['name'], (array) $attributes['set'], true))));
    }

    /**
     * Compares the client's own map listing with the businesses the scans saw around it. Recent review activity of
     * competitors is not reported by the provider, so it is not claimed.
     *
     * @return array{scanned: bool, own: ?array, competitors: list<array>, gaps: list<string>, weak: list<array>, new: list<string>}
     */
    public function competitors(Workspace $agency, Business $business): array
    {
        $own = AgencySeoClientSetting::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->value('own_profile');
        $own = is_string($own) ? json_decode($own, true) : $own;
        $rows = AgencySeoCompetitor::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('excluded', false)->get();
        $top = collect(GeoTrends::competitors((int) $business->id))->keyBy('name');
        $competitors = $rows->map(fn (AgencySeoCompetitor $c): array => [
            'name' => $c->name, 'top3' => $top[$c->name]['top3'] ?? 0, 'points' => $top[$c->name]['points'] ?? 0,
        ] + (array) (((array) $c->metrics)['maps'] ?? []))->sortByDesc('top3')->take(8)->values()->all();

        $gaps = [];
        $rated = array_values(array_filter($competitors, fn ($c) => isset($c['reviews'])));
        if (isset($own['reviews']) && $rated !== []) {
            $counts = array_column($rated, 'reviews');
            sort($counts);
            $median = (int) $counts[intdiv(count($counts), 2)];
            if ($median > $own['reviews']) {
                $gaps[] = 'Nearby competitors typically have '.$median.' reviews; this profile has '.$own['reviews'].'. Ask every completed customer for an honest review.';
            }
        }
        $ratings = array_values(array_filter(array_column($competitors, 'rating'), fn ($r) => $r !== null));
        if (isset($own['rating']) && $ratings !== [] && array_sum($ratings) / count($ratings) - $own['rating'] >= 0.3) {
            $gaps[] = 'Competitors average '.number_format(array_sum($ratings) / count($ratings), 1).' stars against '.number_format((float) $own['rating'], 1).'. Read the low reviews for what to fix.';
        }
        foreach ($this->categorySuggestions($own, $competitors) as $category => $seen) {
            $gaps[] = $seen.' competitors also list the category "'.$category.'". Add it only if it truly describes this business.';
        }
        $services = $this->facts->gather($business)['services'];
        if ($services !== [] && $competitors !== []) {
            $audit = ProfileAudit::latest((int) $business->id);
            if ($audit !== null && count((array) ($audit['profile']['serviceItems'] ?? [])) < count($services)) {
                $gaps[] = 'Not every recorded service is listed on the profile.';
            }
        }

        return [
            'scanned' => $top->isNotEmpty(), 'own' => $own, 'competitors' => $competitors, 'gaps' => $gaps,
            'weak' => GeoTrends::weakAreas((int) $business->id),
            'new' => $rows->where('source', 'scan')->where('created_at', '>=', now()->subDays(30))
                ->filter(fn ($c) => ($top[$c->name]['top3'] ?? 0) > 0)->pluck('name')->values()->all(),
        ];
    }

    /** @return array<string, int> category => how many competitors list it, when at least two do and the client does not */
    private function categorySuggestions(?array $own, array $competitors): array
    {
        if ($own === null) {
            return [];
        }
        $mine = array_map('mb_strtolower', array_filter(array_merge([$own['category'] ?? null], (array) ($own['additional'] ?? []))));
        $seen = [];
        foreach ($competitors as $c) {
            foreach (array_unique(array_filter(array_merge([$c['category'] ?? null], (array) ($c['additional'] ?? [])))) as $category) {
                if (! in_array(mb_strtolower((string) $category), $mine, true)) {
                    $seen[$category] = ($seen[$category] ?? 0) + 1;
                }
            }
        }
        arsort($seen);

        return array_slice(array_filter($seen, fn ($n) => $n >= 2), 0, 3, true);
    }

    /**
     * What MotionGrove does not do through the API, with what Google and the records show, and where to do it.
     *
     * @return list<array{title: string, detail: string, url: string}>
     */
    public function guided(Business $business): array
    {
        $manage = 'https://business.google.com/locations';
        $rules = 'https://support.google.com/business/answer/3038177';
        $audit = ProfileAudit::latest((int) $business->id);
        $profile = (array) ($audit['profile'] ?? []);
        $steps = [];
        $title = (string) ($profile['title'] ?? '');
        $steps[] = ['title' => 'Business name', 'url' => $rules, 'detail' => $title === '' ? 'Use the real-world name only, with no added keywords.'
            : 'Google shows "'.$title.'"; your records say "'.$business->name.'". Change it on Google only if the real-world name differs.'];
        $address = implode(', ', array_filter(array_merge((array) ($profile['storefrontAddress']['addressLines'] ?? []), [$profile['storefrontAddress']['locality'] ?? null])));
        $steps[] = ['title' => 'Address and map pin', 'url' => $manage, 'detail' => ($address === '' ? 'No street address is shown.' : 'Google shows '.$address.'.').' Changing it can require re-verification.'];
        $similar = array_values(array_filter((array) ($audit['similar'] ?? []), fn ($g) => ($g['place_id'] ?? '') !== '' && ($g['place_id'] ?? '') !== ($profile['metadata']['placeId'] ?? '')));
        $steps[] = ['title' => 'Duplicate listings', 'url' => 'https://support.google.com/business/', 'detail' => $similar === [] ? 'No look-alike listing was found at the last read. Google has no API to merge or report duplicates.'
            : 'Similar listings: '.implode('; ', array_map(fn ($g) => trim($g['title'].' '.$g['address']), array_slice($similar, 0, 3))).'. Check whether they are yours and ask Google to merge or remove them.'];
        $steps[] = ['title' => 'Open or closed status, owners and verification', 'url' => $manage, 'detail' => 'Temporarily or permanently closed, managers and verification are changed by the owner on Google.'];
        $steps[] = ['title' => 'Attributes that are not yes/no, and suggested edits from Google', 'url' => (string) ($profile['metadata']['mapsUri'] ?? $manage), 'detail' => 'Review these on Google; accepting or rejecting a suggested edit is the owner\'s decision.'];

        return $steps;
    }
}
