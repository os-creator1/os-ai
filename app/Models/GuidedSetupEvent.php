<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GuidedSetupEvent extends Model
{
    protected $table = 'guided_setup_events';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected $casts = ['meta' => 'array'];
}
