<?php

return [
    /*
    | MotionGrove Mobile (docs/mobile/ARCHITECTURE.md §10).
    |
    | Push is OFF until an operator opts in. Real-time rides the platform's existing broadcast driver
    | (BROADCAST_DRIVER=pusher); nothing here adds infrastructure or a paid service.
    */
    'push' => [
        'enabled' => (bool) env('MOBILE_PUSH_ENABLED', false),
        'expo_url' => env('MOBILE_PUSH_EXPO_URL', 'https://exp.host/--/api/v2/push/send'),
        // Optional: only needed if "enhanced push security" is turned on in the Expo project. A server secret, never sent to a phone.
        'expo_access_token' => env('EXPO_ACCESS_TOKEN'),
        'timeout_seconds' => 10,
        // Local SEO "After every event" pushes. Off until the app version that opens an event follow-up is released:
        // an older app ignores a push kind it does not know, so the tap would open the app and do nothing.
        'event_followups' => (bool) env('MOBILE_PUSH_EVENT_FOLLOWUPS', false),
    ],

    // Closed-app calling must outlive the phone being opened. A phone with a registered native call address keeps its session and its
    // Telnyx credential alive server-side (voice:renew-call-sessions, daily) until the sign-in is this old, then the person must open the
    // app and sign in again. A bounded sliding window, not forever: a lost phone cannot ring indefinitely.
    'calls' => [
        'max_session_days' => (int) env('MOBILE_CALLS_MAX_SESSION_DAYS', 180),
        'renew_within_days' => 10,
    ],

    // An inbound message older than this is history (an import, a replay), never a "new message" notification.
    'fresh_message_seconds' => 600,
];
