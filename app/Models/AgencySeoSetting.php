<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoSetting extends Model
{
    protected $table = 'agency_seo_settings';

    protected $guarded = [];

    protected $casts = [
        'automation_enabled' => 'boolean',
        'auto_onboard' => 'boolean',
        'paused_at' => 'datetime',
        'policies' => 'array',
        'preset_policy' => 'array',
        'gbp_defaults' => 'array',
        'monthly_cap_micros' => 'integer',
        'client_monthly_cap_micros' => 'integer',
        'alert_threshold_percent' => 'integer',
    ];
}
