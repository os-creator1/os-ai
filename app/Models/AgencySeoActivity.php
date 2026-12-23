<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoActivity extends Model
{
    protected $table = 'agency_seo_activities';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'old_value' => 'array',
        'new_value' => 'array',
        'occurred_at' => 'datetime',
        'cost_micros' => 'integer',
    ];

    public function business(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
