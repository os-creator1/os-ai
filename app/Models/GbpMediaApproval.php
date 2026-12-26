<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GbpMediaApproval extends Model
{
    protected $table = 'gbp_media_approvals';

    protected $guarded = [];

    protected $casts = ['decided_at' => 'datetime'];

    public $timestamps = false;
}
