<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgencySeoCompetitor extends Model
{
    protected $table = 'agency_seo_competitors';

    protected $guarded = [];

    protected $casts = [
        'metrics' => 'array',
        'excluded' => 'boolean',
    ];
}
