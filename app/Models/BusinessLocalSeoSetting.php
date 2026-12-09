<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-Business Local SEO automation switches. A Business with no row has every automation OFF.
 */
class BusinessLocalSeoSetting extends Model
{
    public const DEFAULT_DELAY_HOURS = 12;
    public const MIN_DELAY_HOURS = 2;
    public const MAX_DELAY_HOURS = 168;

    protected $fillable = ['business_id', 'auto_review_requests', 'review_delay_hours', 'updated_by_user_id'];

    protected $casts = [
        'auto_review_requests' => 'boolean',
        'review_delay_hours' => 'integer',
    ];

    public static function for(Business $business): self
    {
        return self::query()->firstWhere('business_id', $business->id)
            ?? new self(['business_id' => $business->id, 'auto_review_requests' => false, 'review_delay_hours' => self::DEFAULT_DELAY_HOURS]);
    }

    public function delayHours(): int
    {
        $hours = (int) ($this->review_delay_hours ?: self::DEFAULT_DELAY_HOURS);

        return max(self::MIN_DELAY_HOURS, min(self::MAX_DELAY_HOURS, $hours));
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
