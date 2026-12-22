<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoClientSetting extends Model
{
    protected $table = 'agency_seo_client_settings';

    protected $guarded = [];

    protected $casts = [
        'paused_at' => 'datetime',
        'policies' => 'array',
        'monthly_cap_micros' => 'integer',
        'onboarded_at' => 'datetime',
        'last_audited_at' => 'datetime',
        'next_run_at' => 'datetime',
        'facts' => 'array',
    ];
}
