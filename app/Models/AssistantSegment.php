<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantSegment extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['conditions' => 'array'];
}
