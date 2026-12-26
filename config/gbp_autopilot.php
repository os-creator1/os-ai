<?php

/**
 * Google Business Profile Autopilot (docs/seo/GBP-AUTOPILOT.md). Everything that can act without a fresh click ships
 * switched OFF.
 */
return [
    // Lets a recorded, per-client authorization approve eligible routine items (template posts, rights-approved photos,
    // positive review replies). Off: every item waits for a person, whatever a client's mode says.
    // `workspaces`: uids of the workspaces run by whoever owns the Google Cloud project. Google allows automatic use of
    // that project only for its owner; agencies and end-clients need their own (docs/seo/GBP-AUTOPILOT.md, 1b).
    // Empty means nobody gets Autopilot; everyone keeps Assisted.
    'autopilot' => [
        'enabled' => (bool) env('GBP_AUTOPILOT_ENABLED', false),
        'workspaces' => array_values(array_filter(array_map('trim', explode(',', (string) env('GBP_AUTOPILOT_WORKSPACES', ''))))),
    ],

    // Google-derived history (snapshots, detected changes, audit copies, before-values). The Business Profile API policy
    // caps stored content at 30 days; a higher value here is ignored.
    'history_days' => (int) env('GBP_HISTORY_DAYS', 30),

    // Monthly report (docs/seo/GBP-AUTOPILOT.md, "Google policy decisions"). Both ship off.
    // totals: MotionGrove's own monthly sums, month-over-month columns and review counts. Off: Google's daily values are
    // shown exactly as supplied. shared_link: put Google figures on the unauthenticated report link and its PDF.
    'report' => [
        'totals' => (bool) env('GBP_REPORT_TOTALS_ENABLED', false),
        'shared_link' => (bool) env('GBP_REPORT_SHARED_LINK_ENABLED', false),
    ],

    // Google requires the end client to be told of changes a tool makes to their profile within 48 hours. Off: no
    // email is sent, and therefore Autopilot does not run.
    'notices' => ['enabled' => (bool) env('GBP_CHANGE_NOTICES_ENABLED', false)],

    // An Autopilot authorization lapses after this many days and must be given again.
    'authorization_days' => (int) env('GBP_AUTHORIZATION_DAYS', 180),

    // The Google action adapters for the shared AI action registry. Off until that registry is integrated.
    'ai_actions' => ['enabled' => (bool) env('GBP_AI_ACTIONS_ENABLED', false)],
];
