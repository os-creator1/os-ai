<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A change made to a Google profile that the business must be told about. Holds no Google content. */
class GbpChangeNotice extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['occurred_at' => 'datetime', 'sent_at' => 'datetime'];
}
