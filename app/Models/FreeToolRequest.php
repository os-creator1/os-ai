<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A free review requested on the public Free Tools pages. A request for a person to prepare a review — it never holds
 * findings, and nothing is audited or scored until a person does the work.
 */
class FreeToolRequest extends Model
{
    public const TYPE_GOOGLE_ADS = 'google_ads';

    public const TYPE_LOCAL_SEARCH = 'local_search';

    public const TYPE_WEBSITE_PREVIEW = 'website_preview';

    protected $fillable = [
        'uid', 'submission_key', 'calendar_opened_at', 'email_requested_at', 'review_type', 'business_id', 'business_location_id', 'contact_id', 'name', 'email', 'details', 'source', 'status',
    ];

    protected $casts = [
        'details' => 'array', 'source' => 'array', 'calendar_opened_at' => 'datetime', 'email_requested_at' => 'datetime',
    ];
}
