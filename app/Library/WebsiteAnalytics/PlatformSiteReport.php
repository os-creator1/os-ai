<?php

namespace App\Library\WebsiteAnalytics;

use App\Models\WebsiteAnalyticsEvent;
use App\Models\WebsiteAnalyticsProperty;
use Carbon\CarbonImmutable;

/**
 * Platform Owner → Website Analytics: the public marketing site's report.
 *
 * AnalyticsReport::build() supplies everything it already knows how to compute for one property (visitors, visits, page views,
 * traffic over time with hourly buckets for Today, top pages, referrers, recent activity, timezone and "not measured" days).
 * This class adds only what is specific to the marketing site, from the SAME events and the SAME date window:
 * landing pages, UTM campaigns, and CTA clicks next to confirmed demo bookings.
 *
 * Clicks and completions are different things and are reported separately: a CTA click is an interaction (one stored event per
 * click); a confirmed booking is stored only after the appointment exists. Completed sign-ups cannot be attributed to this site
 * by the existing system (registration does not carry the marketing visit), so they are reported as unavailable, never as zero.
 */
final class PlatformSiteReport
{
    public const DEFAULT_RANGE = '30';

    public function __construct(private readonly AnalyticsReport $reports) {}

    /** @return array<string, mixed> */
    public function build(WebsiteAnalyticsProperty $property, ?string $range, string $timezone, ?string $site = null): array
    {
        $known = (new MarketingSites())->domains();
        $site = $site !== null && in_array($site, $known, true) ? $site : null;
        $report = $this->reports->build($property, $range === null || $range === '' ? self::DEFAULT_RANGE : $range, $timezone, $site, null, null, $known);

        $storage = (string) config('app.timezone', 'UTC');
        $from = CarbonImmutable::parse($report['from'])->setTimezone($storage)->toDateTimeString();
        $to = CarbonImmutable::parse($report['to'])->setTimezone($storage)->toDateTimeString();

        // One marketing website (its domain) or all of them combined; events from before domains were recorded only show in "all".
        $window = fn () => WebsiteAnalyticsEvent::query()->where('property_id', $property->id)->whereBetween('occurred_at', [$from, $to])
            ->when($site !== null, fn ($q) => $q->where('landing', $site));

        // Landing page = the page a visit's first page view (in this range) was on.
        $landings = $seen = $campaigns = $landingOf = [];
        foreach ($window()->where('kind', 'pageview')->orderBy('id')->cursor() as $event) {
            $session = $event->session_id ?? 'e' . $event->id;
            $visitor = $event->visitor_id ?? $session;

            if (! isset($seen[$session])) {
                $seen[$session] = true;
                // Combined view: a page is named with its website's domain, so "/" of each website stays its own row.
                $path = ($site === null && $event->landing !== null ? $event->landing : '') . (string) ($event->path ?? '/');
                $landingOf[$session] = $path;
                $landings[$path] ??= ['path' => $path, 'visits' => 0, 'visitors' => []];
                $landings[$path]['visits']++;
                $landings[$path]['visitors'][$visitor] = true;
            }

            if ($event->utm_source !== null || $event->utm_medium !== null || $event->utm_campaign !== null) {
                $key = implode('|', [$event->utm_campaign, $event->utm_source, $event->utm_medium]);
                $campaigns[$key] ??= ['campaign' => $event->utm_campaign, 'source' => $event->utm_source, 'medium' => $event->utm_medium, 'visits' => [], 'visitors' => []];
                $campaigns[$key]['visits'][$session] = true;
                $campaigns[$key]['visitors'][$visitor] = true;
            }
        }

        $landingRows = array_map(fn ($r) => ['path' => $r['path'], 'visits' => $r['visits'], 'visitors' => count($r['visitors'])], array_values($landings));
        usort($landingRows, fn ($a, $b) => [$b['visits'], $a['path']] <=> [$a['visits'], $b['path']]);

        $campaignRows = array_map(fn ($r) => ['campaign' => $r['campaign'], 'source' => $r['source'], 'medium' => $r['medium'], 'visits' => count($r['visits']), 'visitors' => count($r['visitors'])], array_values($campaigns));
        usort($campaignRows, fn ($a, $b) => [$b['visits'], (string) $a['campaign']] <=> [$a['visits'], (string) $b['campaign']]);

        $clicks = $window()->whereIn('kind', array_values(AnalyticsRecorder::CTA_KINDS))->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');

        // Page engagement: distinct visits per step, as a share of the visits that landed on the pages reporting steps.
        $stepSessions = [];
        $stepPaths = [];
        foreach ($window()->where('kind', 'like', 'step\\_%')->cursor() as $event) {
            $session = $event->session_id ?? 'e' . $event->id;
            $stepSessions[substr((string) $event->kind, 5)][$session] = true;
            if (isset($landingOf[$session])) {
                $stepPaths[$landingOf[$session]] = true;
            }
        }
        $base = 0;
        foreach ($landings as $path => $row) {
            if (isset($stepPaths[$path])) {
                $base += $row['visits'];
            }
        }
        $steps = [];
        foreach (AnalyticsRecorder::STEPS as $name => $label) {
            $n = count($stepSessions[$name] ?? []);
            $steps[] = ['name' => $name, 'label' => $label, 'visits' => $n, 'share' => $base > 0 ? min(100, (int) round($n / $base * 100)) : null];
        }

        return $report + [
            'site' => $site,
            'sites' => (new MarketingSites())->options(),
            'steps' => $base > 0 ? ['base' => $base, 'rows' => $steps] : null,
            'landing_pages' => array_slice($landingRows, 0, 10),
            'utm_campaigns' => array_slice($campaignRows, 0, 12),
            'cta' => [
                'demo_clicks' => (int) ($clicks[AnalyticsRecorder::CTA_KINDS['demo']] ?? 0),
                'signup_clicks' => (int) ($clicks[AnalyticsRecorder::CTA_KINDS['signup']] ?? 0),
                'confirmed_bookings' => (int) $report['totals']['bookings'],
                'completed_signups' => null,
            ],
        ];
    }
}
