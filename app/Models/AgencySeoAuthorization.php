<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoAuthorization extends Model
{
    protected $table = 'agency_seo_authorizations';

    protected $guarded = [];

    protected $casts = ['terms' => 'array', 'max_monthly_micros' => 'integer', 'approved_at' => 'datetime', 'revoked_at' => 'datetime',
        'next_run_at' => 'datetime', 'last_run_at' => 'datetime'];
}
