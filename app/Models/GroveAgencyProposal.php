<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GroveAgencyProposal extends Model
{
    protected $table = 'grove_agency_proposals';

    protected $guarded = ['id'];

    protected $casts = [
        'params' => 'array',
        'preview' => 'array',
        'targets' => 'array',
        'results' => 'array',
        'claimed_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
