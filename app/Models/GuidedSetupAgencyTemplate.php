<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GuidedSetupAgencyTemplate extends Model
{
    protected $table = 'guided_setup_agency_templates';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->uid ??= (string) Str::uuid();
        });
    }

    protected $casts = ['defaults' => 'array'];
}
