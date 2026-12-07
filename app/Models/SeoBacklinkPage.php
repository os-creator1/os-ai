<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoBacklinkPage extends Model
{
    use HasUid;

    public const STATE_PENDING = 'pending';
    public const STATE_OK = 'ok';
    public const STATE_TRANSIENT = 'transient';
    public const STATE_MISSING = 'missing';
    public const STATE_BLOCKED = 'blocked';

    protected $fillable = [
        'business_id', 'venue_id', 'url', 'url_hash', 'host', 'origin', 'fetch_state', 'last_http_status', 'last_error',
        'consecutive_failures', 'title', 'page_kind', 'last_checked_at', 'last_ok_at', 'next_check_at',
    ];

    protected $casts = [
        'last_checked_at' => 'datetime',
        'last_ok_at' => 'datetime',
        'next_check_at' => 'datetime',
    ];

    public function venue(): BelongsTo
    {
        return $this->belongsTo(SeoBacklinkVenue::class, 'venue_id');
    }

    public static function hashUrl(string $url): string
    {
        return hash('sha256', $url);
    }
}
