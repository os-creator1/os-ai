<?php

namespace App\Library\Assistant\Capability;

/**
 * How much harm a capability can do if it is wrong. It never decides WHETHER confirmation is needed — every write is
 * confirmed — it tells a surface how loudly to ask.
 */
enum Risk: string
{
    case Read = 'read';

    /** Internal and easily corrected: one record, nothing leaves MotionGrove. */
    case Low = 'low';

    /** Many records, settings, or something customers will later see. */
    case Medium = 'medium';

    /** Money, contacting people, public content, or hard to undo. */
    case High = 'high';
}
