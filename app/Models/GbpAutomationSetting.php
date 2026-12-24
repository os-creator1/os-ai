<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GbpAutomationSetting extends Model
{
    protected $table = 'gbp_automation_settings';

    protected $guarded = [];

    protected $casts = ['options' => 'array'];
}
