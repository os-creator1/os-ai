<?php

namespace App\Library\AgencySeo;

use Illuminate\Support\Facades\DB;

/**
 * What counts as a measured organic visit: the visitor's referrer was a search engine's own result page. Direct,
 * social and tagged visits are never counted, and a visit without a referrer is not guessed to be organic.
 */
final class OrganicTraffic
{
    /** SQL LIKE patterns for website_analytics_events.referrer_host. */
    public const HOSTS = [
        'www.google.%', 'google.%', 'www.bing.com', 'bing.com', 'duckduckgo.com', '%search.yahoo.com', 'www.ecosia.org', 'search.brave.com',
    ];

    /**
     * Visits, enquiries and bookings from search in a period. A visit keeps the source of its first page view (as the
     * website analytics report does), so a booking recorded without a referrer still belongs to the search it came from.
     *
     * @param  list<int>  $propertyIds
     * @return array{visits: int, enquiries: int, bookings: int}
     */
    public static function counts(array $propertyIds, \DateTimeInterface $from, ?\DateTimeInterface $to = null): array
    {
        $events = fn () => DB::table('website_analytics_events')->whereIn('property_id', $propertyIds);
        $inRange = fn () => $events()->where('occurred_at', '>=', $from)->when($to !== null, fn ($q) => $q->where('occurred_at', '<', $to))->whereNotNull('session_id');

        $organic = [];
        foreach ($inRange()->distinct()->pluck('session_id')->chunk(500) as $chunk) {
            $first = [];
            foreach ($events()->where('kind', 'pageview')->whereIn('session_id', $chunk->all())->orderBy('id')->get(['session_id', 'campaign_id', 'referrer_host']) as $view) {
                $first[$view->session_id] ??= $view->campaign_id === null && self::isSearch($view->referrer_host);
            }
            $organic = array_merge($organic, array_keys(array_filter($first)));
        }

        $count = ['visits' => 0, 'enquiries' => 0, 'bookings' => 0];
        foreach (array_chunk($organic, 500) as $chunk) {
            $of = fn (string $kind) => $inRange()->where('kind', $kind)->whereIn('session_id', array_map('strval', $chunk));
            $count['visits'] += $of('pageview')->distinct()->count('session_id');
            $count['enquiries'] += $of('form_inquiry')->count();
            $count['bookings'] += $of('booking_confirmed')->count();
        }

        return $count;
    }

    private static function isSearch(?string $host): bool
    {
        foreach (self::HOSTS as $pattern) {
            if ($host !== null && preg_match('/^'.str_replace('%', '.*', preg_quote($pattern, '/')).'$/iD', $host) === 1) {
                return true;
            }
        }

        return false;
    }
}
