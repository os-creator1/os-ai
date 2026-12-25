<?php

namespace App\Library\GbpAutopilot;

use App\Models\AgencySeoSetting;
use App\Models\GbpAutomationSetting;

/**
 * One client's Google automation mode and drafting options: the client's own choice, else the agency default, else
 * Assisted. An agency default can never be Autopilot: that needs the client's own recorded authorization.
 */
final class GbpSettings
{
    public const MANUAL = 'manual';

    public const ASSISTED = 'assisted';

    public const AUTOPILOT = 'autopilot';

    public const MODES = [
        self::MANUAL => 'Manual: recommendations and diagnostics only',
        self::ASSISTED => 'Assisted: changes are prepared and wait for approval',
        self::AUTOPILOT => 'Autopilot: authorized routine items run without a click',
    ];

    public const TONES = ['friendly' => 'Friendly', 'professional' => 'Professional', 'warm' => 'Warm and personal'];

    public const DEFAULTS = [
        'tone' => 'friendly', 'signoff' => null, 'notice_email' => null, 'post_days' => [], 'post_every_weeks' => 1, 'posts_per_week' => 1, 'post_weekday' => 2, 'post_templates' => [],
        'tracking' => ['utm_source' => 'google', 'utm_medium' => 'organic', 'utm_campaign' => 'gbp_post'],
    ];

    public static function mode(int $agencyId, int $businessId): string
    {
        $own = GbpAutomationSetting::query()->where('agency_workspace_id', $agencyId)->where('business_id', $businessId)->value('mode');
        if (isset(self::MODES[$own])) {
            return $own;
        }
        $default = self::agencyDefaults($agencyId)['mode'] ?? null;

        return $default === self::MANUAL ? self::MANUAL : self::ASSISTED;
    }

    /** @return array<string, mixed> */
    public static function options(int $agencyId, int $businessId): array
    {
        $own = GbpAutomationSetting::query()->where('agency_workspace_id', $agencyId)->where('business_id', $businessId)->value('options');
        $own = is_string($own) ? (array) json_decode($own, true) : (array) $own;

        // A notice address belongs to one business: never inherited from the agency's defaults.
        return array_merge(self::DEFAULTS, array_diff_key(array_intersect_key(self::agencyDefaults($agencyId), self::DEFAULTS), ['notice_email' => 1]),
            array_intersect_key($own, self::DEFAULTS));
    }

    /** @return array<string, mixed> */
    public static function agencyDefaults(int $agencyId): array
    {
        return (array) (AgencySeoSetting::query()->where('agency_workspace_id', $agencyId)->first()?->gbp_defaults);
    }

    /** @param  array<string, mixed>  $options  only known keys are kept */
    public static function save(int $agencyId, int $businessId, ?string $mode, ?array $options, int $userId): GbpAutomationSetting
    {
        $row = GbpAutomationSetting::query()->firstOrNew(['agency_workspace_id' => $agencyId, 'business_id' => $businessId]);
        if ($mode !== null && isset(self::MODES[$mode])) {
            $row->mode = $mode;
        }
        if ($options !== null) {
            $row->options = array_merge((array) $row->options, array_intersect_key($options, self::DEFAULTS));
        }
        $row->updated_by_user_id = $userId;
        $row->save();

        return $row;
    }
}
