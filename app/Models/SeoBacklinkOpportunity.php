<?php

namespace App\Models;

use App\Enums\Seo\SeoBacklinkStatus;
use App\Enums\Seo\SeoBacklinkType;
use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SeoBacklinkOpportunity extends Model
{
    use HasUid;

    protected $fillable = [
        'business_id', 'location_id', 'venue_id', 'page_id', 'type', 'variant', 'status', 'check_pending', 'fingerprint',
        'priority', 'evidence', 'destination_url', 'recipient_email', 'recipient_contact_id', 'recipient_source',
        'recipient_label', 'draft_subject', 'draft_body', 'first_seen_at', 'last_checked_at', 'sent_at',
        'sent_by_user_id', 'verified_at', 'verified_link_url', 'lost_at', 'last_verified_snapshot', 'dismissed_at',
        'dismissed_by_user_id',
    ];

    protected $casts = [
        'type' => SeoBacklinkType::class,
        'status' => SeoBacklinkStatus::class,
        'check_pending' => 'boolean',
        'evidence' => 'array',
        'last_verified_snapshot' => 'array',
        'first_seen_at' => 'datetime',
        'last_checked_at' => 'datetime',
        'sent_at' => 'datetime',
        'verified_at' => 'datetime',
        'lost_at' => 'datetime',
        'dismissed_at' => 'datetime',
    ];

    public function venue(): BelongsTo
    {
        return $this->belongsTo(SeoBacklinkVenue::class, 'venue_id');
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(SeoBacklinkPage::class, 'page_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function request(): HasOne
    {
        return $this->hasOne(SeoBacklinkRequest::class, 'opportunity_id');
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }
}
