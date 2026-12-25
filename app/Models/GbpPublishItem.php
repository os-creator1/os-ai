<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One item of the Google publishing queue (docs/product/GBP-PUBLISHING.md). Nothing reaches Google until a person
 * approves the item: `approved_by_user_id` and `approved_at` are that consent, recorded per item.
 */
class GbpPublishItem extends Model
{
    use HasUid;

    public const KIND_POST = 'post';

    public const KIND_PHOTO = 'photo';

    public const KIND_REVIEW_REPLY = 'review_reply';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_SENDING = 'sending';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REJECTED = 'rejected';

    public const SOURCE_WEBSITE_PHOTO = 'website_photo';

    public const SOURCE_REVIEW = 'review';

    public const SOURCE_MANUAL = 'manual';

    /** Google's limits: a post summary is at most 1,500 characters; a reply at most 4,096 bytes. */
    public const POST_MAX_CHARS = 1500;

    public const REPLY_MAX_BYTES = 4096;

    protected $fillable = [
        'uid', 'business_id', 'business_google_location_id', 'kind', 'status', 'source', 'body', 'cta_type', 'cta_url',
        'website_asset_id', 'review_resource_name', 'review_rating', 'review_excerpt', 'review_text_expires_at',
        'google_resource_name', 'failure_reason', 'approved_by_user_id', 'approved_at', 'published_at', 'owner_notified_at',
        'topic_type', 'event', 'media_category', 'content_hash', 'reply_state', 'reply_violation',
    ];

    protected $casts = [
        'review_rating' => 'integer',
        'event' => 'array',
        'review_text_expires_at' => 'datetime',
        'approved_at' => 'datetime',
        'published_at' => 'datetime',
        'owner_notified_at' => 'datetime',
    ];

    public function generateUid()
    {
        $this->uid = (string) Str::uuid();
    }

    public function binding(): BelongsTo
    {
        return $this->belongsTo(BusinessGoogleLocation::class, 'business_google_location_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(WebsiteAsset::class, 'website_asset_id');
    }

    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }
}
