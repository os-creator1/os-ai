<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoReportRecord extends Model
{
    use \App\Library\Traits\HasUid;

    public function generateUid()
    {
        $this->uid = (string) \Illuminate\Support\Str::uuid();
    }

    protected $table = 'agency_seo_reports';

    protected $guarded = [];

    protected $casts = [
        'data' => 'array',
        'share_expires_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];
}
