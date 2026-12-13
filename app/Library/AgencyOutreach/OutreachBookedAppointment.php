<?php

namespace App\Library\AgencyOutreach;

use Carbon\CarbonInterface;

final class OutreachBookedAppointment
{
    public function __construct(
        public readonly string $uid,
        public readonly CarbonInterface $start,
    ) {
    }
}
