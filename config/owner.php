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

    // TLS certificate probe of active customer domains (an outbound connection to each domain). Off until enabled.
    'ssl_probe_enabled' => (bool) env('OWNER_APP_SSL_PROBE_ENABLED', false),

    // "Unexpected spending": last 24h of AI cost above this multiple of the 14-day daily average, and above the floor.
    'spend_spike_multiple' => 3.0,
    'spend_spike_floor_microusd' => 1_000_000,

    // The assistant always reads the common requests itself. This additionally lets an AI model classify other wording
    // (only the typed sentence is sent; metered on the platform AI budget).
    'ai_enabled' => (bool) env('OWNER_APP_AI_ENABLED', false),
];
