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
        'quote_follow_up_days' => 3,        // sent quote with no message since
        'stuck_deal_days' => 30,            // open deal unmoved this long
        'stopped_replying_days' => 5,
        'recurring_date_horizon_days' => 60, // how far ahead a past event's anniversary is raised
        'repeat_after_days' => 180,         // two-time customer with nothing this long
        'min_event_bookings' => 5,          // won deals with an event date before event figures appear
        'min_page_sample' => 30,            // previous views before one page is judged
        'conversion_drop_percent' => 25,    // relative fall in the won share
        'min_scan_points' => 20,            // map points in each window before competitors are compared
        'competitor_rise_points' => 15,     // rise in a competitor's top-three share
        'email_failure_percent' => 10,
        'min_ad_conversions' => 10,         // per 14-day window
        'min_ad_clicks' => 50,
        'ad_cost_rise_percent' => 30,
    ],

    'reports' => [
        // Local business hour from which yesterday's briefing is generated.
        'generate_from_hour' => 6,
        'retention_days' => 400,
        'sweep_limit' => 500,
    ],

    // Outbound checks of customers' own website addresses. Off by default.
    'uptime' => [
        'enabled' => env('BUSINESS_INSIGHTS_UPTIME_ENABLED', false),
        'batch' => 200,
    ],

    // Photo booth and event businesses. Shown only once event dates are recorded.
    'events' => [
        'enabled' => true,
        'weekdays' => [6],          // days that count as "open dates" (0 = Sunday)
        'daily_capacity' => 1,      // events one day can take
        'type_field_keys' => ['event_type', 'type_of_event'],
        'venue_field_keys' => ['venue', 'venue_name', 'event_venue'],
        // The recorded field is matched against these first; else the deal title and package.
        'type_keywords' => [
            'wedding' => ['wedding', 'bride', 'reception'],
            'corporate' => ['corporate', 'company', 'conference', 'brand activation', 'holiday party', 'office'],
            'birthday' => ['birthday', 'sweet 16', 'quince'],
            'school' => ['prom', 'school', 'graduation', 'homecoming'],
        ],
    ],

];
