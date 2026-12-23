<?php

/**
 * Agency SEO automation (docs/seo/AGENCY-SEO-IMPLEMENTATION.md). Map-grid scans are paid and ship switched OFF: the
 * feature shows its cost and settings, and nothing is bought until this is enabled and the agency owner approves a scan.
 */
return [
    'geo_grid' => [
        'enabled' => (bool) env('AGENCY_SEO_GEO_GRID_ENABLED', false),
        // Cost FACT for one grid point (one live Google Maps request), micro-USD. Used to quote and reserve.
        'cost_per_point_micros' => (int) env('AGENCY_SEO_GEO_COST_PER_POINT_MICROS', 2000),
    ],

    /*
    | DataForSEO list prices in micro-USD, read from dataforseo.com/pricing on 2026-12-22. Used to quote, reserve and
    | estimate; the provider's reported cost replaces the estimate when it returns one.
    */
    'prices' => [
        // Keywords Data > Google Ads search volume, Live: per request of up to 1,000 keywords.
        'search_volume_request' => (int) env('AGENCY_SEO_PRICE_SEARCH_VOLUME', 90_000),
        // DataForSEO Labs, Live: per request plus per returned item (difficulty, competitor domains).
        'labs_request' => (int) env('AGENCY_SEO_PRICE_LABS_REQUEST', 12_000),
        'labs_item' => (int) env('AGENCY_SEO_PRICE_LABS_ITEM', 120),
    ],

    // Paid keyword research stays off until this is on, DataForSEO is configured and the owner authorizes a monthly maximum.
    'research' => ['enabled' => (bool) env('AGENCY_SEO_RESEARCH_ENABLED', false)],

    // Sending approved profile edits (description, website, phone, hours, services, category, booking link) to Google.
    'gbp_writes' => ['enabled' => (bool) env('AGENCY_SEO_GBP_WRITES_ENABLED', false)],

    // Emailing monthly reports to the recipients the agency owner authorizes.
    'report_email' => ['enabled' => (bool) env('AGENCY_SEO_REPORT_EMAIL_ENABLED', false)],

    // Paid AI writing. Off: content is prepared from templates at no cost.
    'ai_content' => ['enabled' => (bool) env('AGENCY_SEO_AI_CONTENT_ENABLED', false)],

    // Search Console and Analytics. Falls back to the Business Profile OAuth client (same Google Cloud project).
    'google' => [
        'client_id' => env('AGENCY_SEO_GOOGLE_CLIENT_ID', env('GOOGLE_BUSINESS_PROFILE_CLIENT_ID')),
        'client_secret' => env('AGENCY_SEO_GOOGLE_CLIENT_SECRET', env('GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET')),
        'redirect' => env('AGENCY_SEO_GOOGLE_REDIRECT'),
    ],

    // Agency-wide automation presets. Rank checks are weekly; "grid_keywords" is the number of grids per period.
    'presets' => [
        'standard' => ['label' => 'Standard', 'keywords' => 5, 'grid_keywords' => 2, 'grid_size' => 5, 'grid_frequency' => 'monthly', 'competitors' => 10],
        'growth' => ['label' => 'Growth', 'keywords' => 20, 'grid_keywords' => 3, 'grid_size' => 5, 'grid_frequency' => 'monthly', 'competitors' => 10],
        'intensive' => ['label' => 'Intensive', 'keywords' => 20, 'grid_keywords' => 5, 'grid_size' => 7, 'grid_frequency' => 'weekly', 'competitors' => 25],
    ],

    // Monthly AI drafting maximum a preset authorizes per client, micro-USD (two articles and about sixteen short texts).
    'preset_ai_monthly_micros' => 180_000,
];
