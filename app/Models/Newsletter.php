<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One newsletter issue. `content` is this issue's OWN editable copy (never a live link to
 * a saved design); `frozen_*` is the snapshot taken when the owner confirms a send.
 */
class Newsletter extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    protected $table = 'newsletters';

    protected $guarded = ['id'];

    protected $casts = [
        'content' => 'array',
        'frozen_content' => 'array',
        'scheduled_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'dispatch_started_at' => 'datetime',
        'audience_materialized_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->uid ??= (string) Str::uuid();
        });
    }

    public function recipients()
    {
        return $this->hasMany(NewsletterRecipient::class, 'newsletter_id');
    }

    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }
}
