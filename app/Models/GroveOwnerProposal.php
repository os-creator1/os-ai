<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GroveOwnerProposal extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['params' => 'array', 'preview' => 'array', 'result' => 'array', 'expires_at' => 'datetime'];
}
