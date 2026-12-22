<?php

namespace App\Library\AgencySeo;

/**
 * A transparent readiness score: weighted pass/fail checks on measurable facts. A check whose data is unavailable is
 * left OUT of the score (shown as "not measured"), never counted as a failure. It is not a Google ranking prediction.
 */
final class HealthScore
{
    /**
     * @param  array<string, mixed>  $f
     * @return array{score: ?int, areas: list<array{key: string, label: string, score: ?int, checks: list<array{label: string, pass: ?bool}>}>}
     */
    public static function compute(array $f): array
    {
        $mirror = $f['google']['mirror'] ?? null;
        $location = $f['locations'][0] ?? null;
        $site = $f['website'];
        $pages = [];
        foreach ($site['pages'] as $p) {
            $pages[] = ['title' => $p['seo_title'], 'meta' => $p['meta_description']];
        }
        foreach ($site['static'] as $s) {
            foreach ($s['pages'] as $p) {
                $pages[] = ['title' => $p['title'], 'meta' => $p['meta_description']];
            }
        }
        $broken = array_sum(array_map(fn ($s) => count($s['broken_links']), $site['static'])) + ($site['crawl']['broken_links'] ?? 0);
        $critical = $site['audit']['critical'] ?? ($site['crawl']['critical'] ?? null);
        $services = $f['services'];
        $covered = $pages === [] ? null : count(array_filter($services, fn ($s) => KeywordResearch::pageFor($f, $s) !== null));

        $areas = [
            'gbp' => ['Google profile', [
                ['Connected', (bool) $f['google']['connected']],
                ['Verified', $f['google']['connected'] ? (bool) $f['google']['verified'] : null],
                ['Website linked', $mirror === null ? null : ! empty($mirror['website_uri'])],
                ['Phone on profile', $mirror === null ? null : ! empty($mirror['phone_primary'])],
            ]],
            'reviews' => ['Reviews', [
                ['Review link saved', $f['reviews']['link'] !== null],
                ['Automatic requests on', (bool) $f['reviews']['auto']],
            ]],
            'technical' => ['Website technical', [
                ['Website exists', $site['type'] !== 'none'],
                ['No critical audit issues', $critical === null ? null : $critical === 0],
                ['No broken internal links', $site['static'] === [] && $site['crawl'] === null ? null : $broken === 0],
            ]],
            'onpage' => ['On-page', [
                ['Every page has a title', $pages === [] ? null : count(array_filter($pages, fn ($p) => ! empty($p['title']))) === count($pages)],
                ['Every page has a description', $pages === [] ? null : count(array_filter($pages, fn ($p) => ! empty($p['meta']))) === count($pages)],
            ]],
            'local' => ['Local relevance', [
                ['City recorded', $location !== null && $location['city'] !== null],
                ['Phone recorded', $f['business']['phone'] !== null],
                ['Services listed', $services !== []],
            ]],
            'citations' => ['Citations', [
                ['No listings marked wrong', ($f['citations_wrong'] ?? 0) === 0],
            ]],
            'content' => ['Content coverage', [
                ['Each service has a page', $covered === null || $services === [] ? null : $covered === count($services)],
            ]],
            'tracking' => ['Tracking', [
                ['Searches tracked', ($f['rank']['tracked'] ?? 0) > 0],
            ]],
        ];

        $out = [];
        $passed = 0;
        $known = 0;
        foreach ($areas as $key => [$label, $checks]) {
            $k = count(array_filter($checks, fn ($c) => $c[1] !== null));
            $p = count(array_filter($checks, fn ($c) => $c[1] === true));
            $known += $k;
            $passed += $p;
            $out[] = ['key' => $key, 'label' => $label, 'score' => $k === 0 ? null : (int) round($p / $k * 100),
                'checks' => array_map(fn ($c) => ['label' => $c[0], 'pass' => $c[1]], $checks)];
        }

        return ['score' => $known === 0 ? null : (int) round($passed / $known * 100), 'areas' => $out];
    }
}
