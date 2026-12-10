<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One finished event and what came of it afterwards (Local SEO "After every event"). See the migration for the lifecycle.
 */
class BusinessEventFollowUp extends Model
{
    use HasUid;

    public const SOURCE_APPOINTMENT = 'appointment';
    public const SOURCE_OPPORTUNITY = 'opportunity';

    public const STATUS_PENDING = 'pending';
    public const STATUS_DONE = 'done';
    public const STATUS_SKIPPED = 'skipped';

    public const REVIEW_SCHEDULED = 'scheduled';
    public const REVIEW_SENT = 'sent';
    public const REVIEW_SKIPPED = 'skipped';
    public const REVIEW_FAILED = 'failed';

    protected $table = 'business_event_followups';

    protected $fillable = [
        'business_id', 'business_location_id', 'contact_id', 'source_type', 'source_id', 'event_date', 'venue_name',
        'venue_city', 'status', 'photo_asset_uids', 'area_slug', 'review_state', 'review_reason', 'review_send_at',
        'seo_review_request_id', 'owner_notified_at', 'completed_at', 'completed_by_user_id',
    ];

    protected $casts = [
        'event_date' => 'date',
        'photo_asset_uids' => 'array',
        'review_send_at' => 'datetime',
        'owner_notified_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contacts::class, 'contact_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
