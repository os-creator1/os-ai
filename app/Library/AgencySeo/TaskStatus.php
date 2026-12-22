<?php

namespace App\Library\AgencySeo;

/** The lifecycle of one SEO task. Superseded = the reason for it went away before anyone acted. */
enum TaskStatus: string
{
    case Discovered = 'discovered';
    case Analyzing = 'analyzing';
    case Prepared = 'prepared';
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case Scheduled = 'scheduled';
    case Executing = 'executing';
    case Completed = 'completed';
    case Verified = 'verified';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Snoozed = 'snoozed';
    case Blocked = 'blocked';
    case RolledBack = 'rolled_back';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingApproval => 'Waiting for approval',
            self::Blocked => 'Needs a manual step',
            self::RolledBack => 'Rolled back',
            self::Superseded => 'No longer needed',
            default => ucfirst($this->value),
        };
    }

    /** Still open: a change in the underlying facts rewrites or closes these. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Discovered, self::Analyzing, self::Prepared, self::AwaitingApproval, self::Snoozed, self::Blocked], true);
    }
}
