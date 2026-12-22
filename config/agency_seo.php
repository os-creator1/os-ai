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
];
