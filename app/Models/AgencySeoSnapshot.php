<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoSnapshot extends Model
{
    protected $table = 'agency_seo_snapshots';

    protected $guarded = [];

    protected $casts = [
        'captured_on' => 'date',
        'health_breakdown' => 'array',
        'avg_map_position' => 'float',
    ];
}
