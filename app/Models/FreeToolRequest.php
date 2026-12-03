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

    protected $fillable = [
        'uid', 'review_type', 'business_id', 'business_location_id', 'contact_id', 'name', 'email', 'details', 'source', 'status',
    ];

    protected $casts = ['details' => 'array', 'source' => 'array'];
}
