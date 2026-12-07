<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A private team note (or assignment/status event) on an SMS conversation. Never a message, never sent. */
class ChatBoxNote extends Model
{
    public const KIND_NOTE = 'note';
    public const KIND_ASSIGNMENT = 'assignment';
    public const KIND_STATUS = 'status';

    protected $fillable = ['uid', 'box_id', 'business_id', 'user_id', 'kind', 'body'];

    protected static function booted(): void
    {
        static::creating(function (self $note): void {
            $note->uid ??= (string) Str::uuid();
        });
    }
}
