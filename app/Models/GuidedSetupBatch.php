<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GuidedSetupBatch extends Model
{
    protected $table = 'guided_setup_batches';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->uid ??= (string) Str::uuid();
        });
    }

}
