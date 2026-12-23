<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoContent extends Model
{
    use \App\Library\Traits\HasUid;

    public function generateUid()
    {
        $this->uid = (string) \Illuminate\Support\Str::uuid();
    }

    protected $table = 'agency_seo_contents';

    protected $guarded = [];

    protected $casts = ['meta' => 'array', 'scheduled_for' => 'date', 'published_at' => 'datetime', 'cost_micros' => 'integer'];
}
