<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GbpProfileChange extends Model
{
    protected $table = 'gbp_profile_changes';

    protected $guarded = [];

    protected $casts = ['before' => 'encrypted:array', 'after' => 'encrypted:array', 'detected_at' => 'datetime'];

    public $timestamps = false;
}
