<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One Calendar appointment that belongs to an Outreach prospect. The conversion itself lives on the
 * campaign member (`booked_at`); this row is the evidence, the current appointment state and the
 * reason a campaign was (or was deliberately not) credited.
 */
class AgencyProspectBooking extends Model
{
    public const ATTR_EXPLICIT = 'explicit';
    public const ATTR_WINDOW = 'window';
    public const ATTR_MANUAL = 'manual';
    public const ATTR_AMBIGUOUS = 'ambiguous';
    public const ATTR_UNATTRIBUTED = 'unattributed';
    public const ATTR_RETAINED = 'retained';
    public const ATTR_CONFLICT = 'conflict';

    protected $fillable = [
        'workspace_id', 'prospect_id', 'appointment_id', 'business_id', 'campaign_id', 'campaign_member_id',
        'attribution', 'match_method', 'credited', 'status', 'start_at', 'booked_at', 'evidence',
    ];

    protected $casts = [
        'credited' => 'boolean',
        'start_at' => 'datetime',
        'booked_at' => 'datetime',
        'evidence' => 'array',
    ];
}
