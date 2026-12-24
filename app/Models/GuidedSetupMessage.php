<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GuidedSetupMessage extends Model
{
    protected $table = 'guided_setup_messages';

    protected $guarded = ['id'];

    protected $casts = ['payload' => 'array'];
}
