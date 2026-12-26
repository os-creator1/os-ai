<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantFile extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['headers' => 'array', 'expires_at' => 'datetime'];

    protected $hidden = ['path'];
}
