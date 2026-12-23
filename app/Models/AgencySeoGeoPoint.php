<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoGeoPoint extends Model
{
    protected $table = 'agency_seo_geo_points';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'competitors' => 'array',
        'lat' => 'float',
        'lng' => 'float',
    ];
}
