<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GuidedSetupSource extends Model
{
    protected $table = 'guided_setup_sources';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->uid ??= (string) Str::uuid();
        });
    }

    protected $casts = ['meta' => 'array'];

    protected $hidden = ['body'];
}
