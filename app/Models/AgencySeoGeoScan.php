<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoGeoScan extends Model
{
    use \App\Library\Traits\HasUid;

    public function generateUid()
    {
        $this->uid = (string) \Illuminate\Support\Str::uuid();
    }

    protected $table = 'agency_seo_geo_scans';

    protected $guarded = [];

    protected $casts = [
        'radius_km' => 'float',
        'center_lat' => 'float',
        'center_lng' => 'float',
        'reserved_micros' => 'integer',
        'actual_micros' => 'integer',
        'completed_at' => 'datetime',
    ];

    public function points(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AgencySeoGeoPoint::class, 'scan_id');
    }
}
