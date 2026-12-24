<?php

/*
|--------------------------------------------------------------------------
| Business Intelligence and proactive recommendations
|--------------------------------------------------------------------------
|
| Extends the Growth Center (RFC-002 Opportunity Engine). With `enabled` off
| the product behaves exactly as before: no extra rules, readers, routes or
| scheduled work. Every number a signal compares against lives under
| `thresholds` and is clamped by InsightThresholds.
*/

return [
    'enabled' => env('BUSINESS_INSIGHTS_ENABLED', false),

    'thresholds' => [
        'next_action_after_days' => 3,      // open deal this old with nothing scheduled
        'event_approaching_days' => 14,     // open deal whose event date is this close
        'slow_response_minutes' => 60,      // median first reply slower than this
        'missed_call_window_days' => 7,
        'conflict_horizon_days' => 30,
        'outcome_grace_hours' => 48,        // ended appointment still "scheduled"
        'booking_prep_days' => 7,           // upcoming booking with money/signature outstanding
        'payment_due_days' => 7,
        'sms_failure_percent' => 10,
        'traffic_drop_percent' => 30,
        'form_drop_percent' => 30,
        'form_silent_days' => 14,
        'tracking_silent_days' => 14,
        'workflow_inactive_days' => 30,
        'followup_lead_minimum' => 10,      // new leads in 30 days before suggesting a follow-up
        'min_rate_sample' => 20,            // below this, no percentage is compared at all
        'min_response_sample' => 8,
        'min_traffic_sample' => 100,        // previous-period pageviews
        'min_demand_history' => 30,         // past bookings before a "busy weekday" is claimed
    ],

    'reports' => [
        // Local business hour from which yesterday's briefing is generated.
        'generate_from_hour' => 6,
        'retention_days' => 400,
        'sweep_limit' => 500,
    ],

    'agency' => [
        'client_cap' => 100,
    ],
];
