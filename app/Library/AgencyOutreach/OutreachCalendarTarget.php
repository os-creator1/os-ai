<?php

namespace App\Library\AgencyOutreach;

/** The Agency's configured booking type, as Outreach scheduling needs to know it. */
final class OutreachCalendarTarget
{
    public function __construct(
        public readonly int $bookingTypeId,
        public readonly string $name,
        /** The Business (calendar) timezone: owns the slot grid and booking hours. */
        public readonly string $timezone,
        public readonly int $durationMinutes,
        /** The configured meeting location label ("Zoom", an address, ...), shown in the confirmation. */
        public readonly ?string $where = null,
        public readonly ?string $instructions = null,
    ) {
    }
}
