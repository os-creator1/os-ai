<?php

/**
 * Google Business Profile Autopilot (docs/seo/GBP-AUTOPILOT.md). Everything that can act without a fresh click ships
 * switched OFF.
 */
return [
    // Lets a recorded, per-client authorization approve eligible routine items (template posts, rights-approved photos,
    // positive review replies). Off: every item waits for a person, whatever a client's mode says.
    'autopilot' => ['enabled' => (bool) env('GBP_AUTOPILOT_ENABLED', false)],

    // Google-derived history (snapshots, detected changes, audit copies, before-values). The Business Profile API policy
    // caps stored content at 30 days; a higher value here is ignored.
    'history_days' => (int) env('GBP_HISTORY_DAYS', 30),

    // The Google action adapters for the shared AI action registry. Off until that registry is integrated.
    'ai_actions' => ['enabled' => (bool) env('GBP_AI_ACTIONS_ENABLED', false)],
];
