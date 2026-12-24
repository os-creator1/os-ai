<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What one person wants surfaced first, or not at all, for one Business. */
class BusinessInsightPreference extends Model
{
    protected $fillable = ['business_id', 'user_id', 'muted_categories', 'priority_categories'];

    protected $casts = ['muted_categories' => 'array', 'priority_categories' => 'array',
        'briefing_memory' => 'array'];
}
