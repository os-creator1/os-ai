<?php

/*
 * Grove AI. Everything customer-facing beyond the existing Home assistant is behind a flag that is off by default.
 */
return [
    // The /grove conversation + action API (used by AI Home, onboarding and mobile).
    'api_enabled' => (bool) env('GROVE_API_ENABLED', false),

    // The platform-owner action registry. Never enables anything for customers.
    'owner_actions_enabled' => (bool) env('GROVE_OWNER_ACTIONS_ENABLED', false),

    // Saved business memory (the "remember that…" action and its API).
    'memory_enabled' => (bool) env('GROVE_MEMORY_ENABLED', true),

    // Everything added after the original Home assistant is off until switched on: with `php artisan grove:rollout`
    // (per account or by percentage), by the platform owner, or here ("contacts,crm", or "*" for all).
    'enabled_modules' => array_values(array_filter(array_map('trim', explode(',', (string) env('GROVE_ENABLED_MODULES', ''))))),

    // Emergency stop: no assistant action runs while this is true (also `php artisan grove:rollout kill`).
    'kill_switch' => (bool) env('GROVE_KILL_SWITCH', false),

    // Comma-separated module keys to switch off (contacts, conversations, crm, calendar, automations, marketing,
    // business, money, website, agency, analytics).
    'disabled_modules' => array_values(array_filter(array_map('trim', explode(',', (string) env('GROVE_DISABLED_MODULES', ''))))),

    'files' => [
        'max_bytes' => (int) env('GROVE_FILE_MAX_BYTES', 2 * 1024 * 1024),
        'max_rows' => (int) env('GROVE_FILE_MAX_ROWS', 1000),
        'ttl_hours' => 24,
    ],

    // A lower monthly model-spend ceiling per Business than the AI route budgets, in micro-USD. 0 = no extra cap.
    'business_monthly_cap_microusd' => (int) env('GROVE_BUSINESS_MONTHLY_CAP_MICROUSD', 0),


    // The Google Business Profile project's action catalogue. Used only when the class exists and it is switched on.
    'gbp_catalog' => env('GROVE_GBP_CATALOG', 'App\\Library\\GbpAutopilot\\Actions\\Catalog'),
];
