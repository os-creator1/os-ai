<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantFile extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['export_contact_ids' => 'array', 'headers' => 'array', 'expires_at' => 'datetime'];

    protected $hidden = ['path', 'export_contact_ids'];
}
