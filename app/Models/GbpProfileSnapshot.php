<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GbpProfileSnapshot extends Model
{
    protected $table = 'gbp_profile_snapshots';

    protected $guarded = [];

    protected $casts = ['data' => 'encrypted:array', 'captured_at' => 'datetime'];

    public $timestamps = false;
}
