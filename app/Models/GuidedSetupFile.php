<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class GuidedSetupFile extends Model
{
    protected $table = 'guided_setup_files';

    protected $guarded = ['id'];

    protected $hidden = ['bytes_base64'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->uid ??= (string) Str::uuid();
        });
    }

    public function bytes(): string
    {
        return (string) base64_decode((string) $this->bytes_base64, true);
    }
}
