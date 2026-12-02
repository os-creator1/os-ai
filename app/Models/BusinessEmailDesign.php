<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A Business's saved email design. Starting from one COPIES its content. */
class BusinessEmailDesign extends Model
{
    protected $table = 'business_email_designs';

    protected $guarded = ['id'];

    protected $casts = ['content' => 'array'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->uid ??= (string) Str::uuid();
        });
    }
}
