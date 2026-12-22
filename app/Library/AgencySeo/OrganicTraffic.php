<?php

namespace App\Library\AgencySeo;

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
}
