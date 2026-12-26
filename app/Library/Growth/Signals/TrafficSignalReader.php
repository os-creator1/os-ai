<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Website traffic, forms, tracking and domain health from first-party analytics and domain rows. */
final class TrafficSignalReader extends SignalReader
{
    public function domain(): string
    {
        return 'traffic';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::WebsiteGeneration;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $this->domains($business, $facts);
        $this->formFailures($business, $now, $facts);
        $this->downtime($business, $now, $facts);

        $properties = DB::table('website_analytics_properties')->where('business_id', $business->id)->pluck('collection_started_at', 'id');
        $published = DB::table('websites as w')
            ->join('website_revisions as r', 'r.id', '=', 'w.published_revision_id')
            ->where('w.business_id', $business->id)
            ->where('w.status', 'published')
            ->get(['w.id', 'r.created_at as published_at']);
        $silentDays = $this->limits->get('tracking_silent_days');
        $live = $published->filter(fn ($w) => $w->published_at !== null && CarbonImmutable::parse($w->published_at)->lte($now->subDays($silentDays)));
        $facts->population('tracking_missing', $live->count());

        $kinds = fn (CarbonImmutable $from, CarbonImmutable $to) => $properties->isEmpty() ? collect() : DB::table('website_analytics_events')
            ->whereIn('property_id', $properties->keys()->all())
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<', $to)
            ->groupBy('kind')
            ->selectRaw('kind, COUNT(*) AS c')
            ->pluck('c', 'kind');

        $recent = $kinds($now->subDays($silentDays), $now);

        if ($live->isNotEmpty() && (int) ($recent['pageview'] ?? 0) === 0) {
            $facts->put('tracking_missing', 0, ['count' => $live->count(), 'window_days' => $silentDays, 'uids' => []]);
        }

        if ($properties->isEmpty()) {
            return;
        }

        // A comparison needs both whole periods to have been collected.
        $startedAt = CarbonImmutable::parse($properties->min());

        if ($startedAt->lte($now->subDays(56))) {
            $this->comparisons($kinds($now->subDays(28), $now), $kinds($now->subDays(56), $now->subDays(28)), $facts);
        }

        $this->pageDeclines($properties->keys()->all(), $startedAt, $now, $facts);
        $this->silentForms($now, $startedAt, $kinds($now->subDays($this->limits->get('form_silent_days')), $now), $facts);
    }

    private function comparisons($current, $previous, SignalFacts $facts): void
    {
        $now = (int) ($current['pageview'] ?? 0);
        $before = (int) ($previous['pageview'] ?? 0);
        $facts->population('traffic_drop', $before);

        if ($before >= $this->limits->get('min_traffic_sample') && $now * 100 <= $before * (100 - $this->limits->get('traffic_drop_percent'))) {
            $facts->put('traffic_drop', 0, [
                'count' => $before - $now, 'current' => $now, 'previous' => $before,
                'percent' => (int) round(($before - $now) * 100 / $before), 'window_days' => 28, 'uids' => [],
            ]);
        }

        $opens = (int) ($current['form_open'] ?? 0);
        $previousOpens = (int) ($previous['form_open'] ?? 0);
        $min = $this->limits->get('min_rate_sample');
        $facts->population('form_conversion_drop', min($opens, $previousOpens));

        if ($opens < $min || $previousOpens < $min) {
            return;
        }

        $rate = (int) ($current['form_inquiry'] ?? 0) / $opens;
        $previousRate = (int) ($previous['form_inquiry'] ?? 0) / $previousOpens;

        if ($previousRate > 0 && $rate <= $previousRate * (1 - $this->limits->get('form_drop_percent') / 100)) {
            $facts->put('form_conversion_drop', 0, [
                'count' => $opens, 'current_percent' => (int) round($rate * 100), 'previous_percent' => (int) round($previousRate * 100),
                'previous_opens' => $previousOpens, 'window_days' => 28, 'uids' => [],
            ]);
        }
    }

    private function silentForms(CarbonImmutable $now, CarbonImmutable $startedAt, $window, SignalFacts $facts): void
    {
        $days = $this->limits->get('form_silent_days');
        $opens = (int) ($window['form_open'] ?? 0);
        $facts->population('form_silent', $opens);

        if ($startedAt->lte($now->subDays($days)) && $opens >= $this->limits->get('min_rate_sample') && (int) ($window['form_inquiry'] ?? 0) === 0) {
            $facts->put('form_silent', 0, ['count' => $opens, 'window_days' => $days, 'uids' => []]);
        }
    }

    /** Pages that lost visitors, judged only when the page had enough views to judge. */
    private function pageDeclines(array $propertyIds, CarbonImmutable $startedAt, CarbonImmutable $now, SignalFacts $facts): void
    {
        if ($startedAt->gt($now->subDays(56))) {
            return;
        }

        $views = fn (CarbonImmutable $from, CarbonImmutable $to) => DB::table('website_analytics_events')
            ->whereIn('property_id', $propertyIds)
            ->where('kind', 'pageview')
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<', $to)
            ->whereNotNull('path')
            ->groupBy('path')
            ->orderByRaw('COUNT(*) DESC')
            ->limit(100)
            ->selectRaw('path, COUNT(*) AS c')
            ->pluck('c', 'path');

        $previous = $views($now->subDays(56), $now->subDays(28))->filter(fn ($c) => $c >= $this->limits->get('min_page_sample'));
        $current = $views($now->subDays(28), $now);
        $facts->population('page_decline', $previous->count());
        $pages = [];

        foreach ($previous as $path => $before) {
            $after = (int) ($current[$path] ?? 0);

            if ($after * 100 <= $before * (100 - $this->limits->get('traffic_drop_percent'))) {
                $pages[] = ['path' => mb_substr((string) $path, 0, 120), 'previous' => (int) $before, 'current' => $after];
            }
        }

        if ($pages !== []) {
            $facts->put('page_decline', 0, ['count' => count($pages), 'pages' => array_slice($pages, 0, 5), 'window_days' => 28, 'uids' => []]);
        }
    }

    /**
     * Inquiries that reached the form, got a contact, and then did not become
     * the lead the form is set to create (its pipeline could not take it).
     */
    private function formFailures(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $query = DB::table('website_form_submissions as s')
            ->join('website_forms as f', 'f.id', '=', 's.website_form_id')
            ->where('f.business_id', $business->id)
            ->where('f.create_opportunity', true)
            ->where('s.is_spam', false)
            ->whereNotNull('s.contact_id')
            ->where('s.created_at', '>=', $now->subDays(30));

        $facts->population('form_failures', (clone $query)->count());
        $failed = (clone $query)->whereNull('s.crm_opportunity_id')->count();

        if ($failed > 0) {
            $facts->put('form_failures', 0, ['count' => $failed, 'window_days' => 30, 'uids' => []]);
        }
    }

    /** Stored uptime results only; the probe itself is a separate, switched-off-by-default job. */
    private function downtime(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $checks = DB::table('business_website_checks')
            ->where('business_id', $business->id)
            ->where('checked_at', '>=', $now->subHours(6))
            ->get(['consecutive_failures']);

        $facts->population('downtime', $checks->count());
        $down = $checks->where('consecutive_failures', '>=', 2)->count();

        if ($down > 0) {
            $facts->put('downtime', 0, ['count' => $down, 'uids' => []]);
        }
    }

    private function domains(Business $business, SignalFacts $facts): void
    {
        $domains = DB::table('website_domains as d')
            ->join('websites as w', 'w.id', '=', 'd.website_id')
            ->where('w.business_id', $business->id)
            ->limit(100)
            ->get(['d.status', 'd.failure_reason']);

        $facts->population('domain_problem', $domains->count());

        foreach ($domains as $domain) {
            if ($domain->status === 'failed') {
                $facts->hit('domain_problem', null);
            }
        }
    }
}
