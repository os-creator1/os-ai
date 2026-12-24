<?php

declare(strict_types=1);

namespace App\Library\Insights;

/** The only reader of config/business_insights.php thresholds, clamped so a bad value cannot disable or flood a signal. */
final class InsightThresholds
{
    /** key => [default, min, max] */
    private const BOUNDS = [
        'next_action_after_days' => [3, 1, 90],
        'event_approaching_days' => [14, 1, 180],
        'slow_response_minutes' => [60, 5, 10080],
        'missed_call_window_days' => [7, 1, 30],
        'conflict_horizon_days' => [30, 1, 180],
        'outcome_grace_hours' => [48, 1, 720],
        'booking_prep_days' => [7, 1, 60],
        'payment_due_days' => [7, 1, 60],
        'sms_failure_percent' => [10, 1, 100],
        'traffic_drop_percent' => [30, 5, 95],
        'form_drop_percent' => [30, 5, 95],
        'form_silent_days' => [14, 3, 90],
        'tracking_silent_days' => [14, 3, 90],
        'workflow_inactive_days' => [30, 7, 365],
        'followup_lead_minimum' => [10, 3, 1000],
        'min_rate_sample' => [20, 10, 10000],
        'min_response_sample' => [8, 5, 1000],
        'min_traffic_sample' => [100, 30, 1000000],
        'min_demand_history' => [30, 20, 10000],
        'quote_follow_up_days' => [3, 1, 60],
        'stuck_deal_days' => [30, 7, 365],
        'stopped_replying_days' => [5, 2, 90],
        'recurring_date_horizon_days' => [60, 14, 180],
        'repeat_after_days' => [180, 30, 1095],
        'min_event_bookings' => [5, 3, 100],
        'min_page_sample' => [30, 10, 100000],
        'conversion_drop_percent' => [25, 5, 95],
        'min_scan_points' => [20, 10, 10000],
        'competitor_rise_points' => [15, 5, 100],
        'email_failure_percent' => [10, 1, 100],
        'min_ad_conversions' => [10, 5, 100000],
        'min_ad_clicks' => [50, 20, 1000000],
        'ad_cost_rise_percent' => [30, 5, 500],
    ];

    public function get(string $key): int
    {
        if (! isset(self::BOUNDS[$key])) {
            throw new \InvalidArgumentException("Unknown insight threshold [{$key}].");
        }

        [$default, $min, $max] = self::BOUNDS[$key];
        $configured = config('business_insights.thresholds.' . $key, $default);

        return is_numeric($configured) ? max($min, min($max, (int) $configured)) : $default;
    }
}
