<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SeoBacklinkVenue extends Model
{
    use HasUid;

    protected $fillable = [
        'business_id', 'location_id', 'name', 'name_key', 'website_url', 'website_host', 'url_origin', 'contact_id',
        'contact_email', 'relationship_evidence', 'suppressed_at', 'suppressed_by_user_id', 'last_checked_at',
        'next_check_at', 'created_by_user_id',
    ];

    protected $casts = [
        'relationship_evidence' => 'array',
        'suppressed_at' => 'datetime',
        'last_checked_at' => 'datetime',
        'next_check_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function pages(): HasMany
    {
        return $this->hasMany(SeoBacklinkPage::class, 'venue_id');
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(SeoBacklinkOpportunity::class, 'venue_id');
    }

    public function isSuppressed(): bool
    {
        return $this->suppressed_at !== null;
    }
}
