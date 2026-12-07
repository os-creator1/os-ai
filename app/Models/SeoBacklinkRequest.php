<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoBacklinkRequest extends Model
{
    use HasUid;

    public const STATE_SENDING = 'sending';
    public const STATE_SENT = 'sent';
    public const STATE_FAILED = 'failed';
    public const STATE_UNCONFIRMED = 'unconfirmed';

    protected $fillable = [
        'business_id', 'opportunity_id', 'contact_id', 'to_email', 'subject', 'body', 'approved_by_user_id',
        'approved_at', 'state', 'failure_reason', 'attempt', 'business_email_message_id', 'sent_at',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(SeoBacklinkOpportunity::class, 'opportunity_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /** The BusinessEmailSender operation key. Stable across retries of the same content; bumped after a rejected attempt. */
    public function operationKey(): string
    {
        return 'seo-backlink:' . $this->opportunity_id . ':' . $this->attempt;
    }
}
