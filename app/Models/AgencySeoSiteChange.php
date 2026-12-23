<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoSiteChange extends Model
{
    use \App\Library\Traits\HasUid;

    public function generateUid()
    {
        $this->uid = (string) \Illuminate\Support\Str::uuid();
    }

    protected $table = 'agency_seo_site_changes';

    protected $guarded = [];

    protected $casts = ['value' => 'array', 'published_at' => 'datetime', 'verified_at' => 'datetime'];
}
