<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GbpAutopilotAuthorization extends Model
{
    protected $table = 'gbp_autopilot_authorizations';

    protected $guarded = [];

    protected $casts = ['terms' => 'array', 'granted_at' => 'datetime', 'revoked_at' => 'datetime'];
}
