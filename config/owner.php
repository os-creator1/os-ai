<?php

/**
 * MotionGrove Owner — the private platform-owner application (docs/owner-app/README.md).
 * Everything here is server-side. The app itself holds no configuration beyond the server origin.
 */
return [
    // Master switch. While false every /api/owner/v1 route answers 404.
    'enabled' => (bool) env('OWNER_APP_ENABLED', false),

    'access_token_minutes' => (int) env('OWNER_APP_ACCESS_MINUTES', 15),
    // Idle limit: a device not used for this long must enroll again.
    'idle_days' => (int) env('OWNER_APP_IDLE_DAYS', 14),
    // Hard limit from enrollment, however often the device is used.
    'device_max_days' => (int) env('OWNER_APP_DEVICE_MAX_DAYS', 90),
    'step_up_minutes' => (int) env('OWNER_APP_STEP_UP_MINUTES', 5),
    'enrollment_minutes' => 10,

    // One-tap shortcuts on an account. Each only fills in an ordinary action: the same preview, confirmation, password
    // re-entry and audit apply. `args` are fixed, `defaults` are filled in and can be changed before the preview.
    'trial_preset_days' => array_values(array_filter(array_map('intval', explode(',', (string) env('OWNER_APP_TRIAL_PRESETS', '7,14,28,30'))), fn ($d) => $d >= 1 && $d <= 365)),
    'presets' => [
        ['key' => 'extend_trial', 'label' => 'Extend the trial', 'action' => 'owner_set_trial', 'args' => [], 'defaults' => ['days' => 7]],
        ['key' => 'comp_growth', 'label' => 'Complimentary Growth', 'action' => 'owner_complimentary_access', 'args' => ['op' => 'grant', 'tier' => 'growth'], 'defaults' => []],
        ['key' => 'comp_agency', 'label' => 'Complimentary Agency', 'action' => 'owner_complimentary_access', 'args' => ['op' => 'grant', 'tier' => 'agency'], 'defaults' => []],
        ['key' => 'temporary_seo', 'label' => 'Temporary SEO access', 'action' => 'owner_set_module', 'args' => ['module' => 'seo', 'state' => 'enabled'], 'defaults' => ['days' => 14]],
        ['key' => 'all_modules', 'label' => 'Enable all eligible modules', 'action' => 'owner_set_module', 'args' => ['module' => 'all', 'state' => 'enabled'], 'defaults' => []],
        ['key' => 'standard', 'label' => 'Restore standard plan permissions', 'action' => 'owner_set_module', 'args' => ['module' => 'all', 'state' => 'default'], 'defaults' => []],
    ],

    // TLS certificate probe of active customer domains (an outbound connection to each domain). Off until enabled.
    'ssl_probe_enabled' => (bool) env('OWNER_APP_SSL_PROBE_ENABLED', false),

    // Website downtime checks of active customer domains (an outbound request to each). Off until enabled.
    'uptime_probe_enabled' => (bool) env('OWNER_APP_UPTIME_PROBE_ENABLED', false),

    // Owner notifications to enrolled phones. They are always recorded in the app; pushes also need MOBILE_PUSH_ENABLED.
    'push_enabled' => (bool) env('OWNER_APP_PUSH_ENABLED', false),

    // "Unexpected spending": last 24h of AI cost above this multiple of the 14-day daily average, and above the floor.
    'spend_spike_multiple' => 3.0,
    'spend_spike_floor_microusd' => 1_000_000,

    // The assistant always reads the common requests itself. This additionally lets an AI model classify other wording
    // (only the typed sentence is sent; metered on the platform AI budget).
    'ai_enabled' => (bool) env('OWNER_APP_AI_ENABLED', false),
];
