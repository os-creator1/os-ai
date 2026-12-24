<?php

namespace App\Models;

use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;

/** One stored period aggregate. Built only by InsightReportService. */
class BusinessInsightReport extends Model
{
    use HasUid;

    protected $fillable = ['business_id', 'period', 'period_start', 'period_end', 'timezone', 'payload', 'generated_at'];

    protected $casts = ['payload' => 'array', 'generated_at' => 'datetime'];
}
