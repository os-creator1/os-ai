<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One "Call me, then call the lead" attempt for one workflow execution + step. See the migration for the lifecycle. */
class AutomationCallAttempt extends Model
{
    public const RINGING_STAFF = 'ringing_staff';
    public const ACCEPTING = 'accepting';
    public const STAFF_RINGING = 'staff_ringing';
    public const STAFF_CONNECTED = 'staff_connected';
    public const DIALING_LEAD = 'dialing_lead';
    public const CONNECTED = 'connected';
    public const COMPLETED = 'completed';
    public const DECLINED = 'declined';
    public const TIMED_OUT = 'timed_out';
    public const STAFF_UNAVAILABLE = 'staff_unavailable';
    public const STAFF_ENDED = 'staff_ended';
    public const LEAD_UNREACHABLE = 'lead_unreachable';
    public const LEAD_NOT_CALLED = 'lead_not_called';
    public const FAILED = 'failed';

    /** Statuses after which nothing can change and no call is live. */
    public const TERMINAL = [self::COMPLETED, self::DECLINED, self::TIMED_OUT, self::STAFF_UNAVAILABLE, self::STAFF_ENDED, self::LEAD_UNREACHABLE, self::LEAD_NOT_CALLED, self::FAILED];

    protected $table = 'automation_call_attempts';

    protected $guarded = [];

    protected $casts = [
        'invited_at' => 'datetime', 'expires_at' => 'datetime', 'accepted_at' => 'datetime', 'staff_connected_at' => 'datetime',
        'lead_dial_claimed_at' => 'datetime', 'lead_answered_at' => 'datetime', 'finished_at' => 'datetime',
    ];

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL, true);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contacts::class, 'contact_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(AutomationEnrollment::class, 'enrollment_id');
    }
}
