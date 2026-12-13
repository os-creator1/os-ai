<?php

namespace App\Library\AgencyOutreach;

/** The scheduling handler took this inbound. `reason` is why NO reply went out (null = a reply was sent or is queued). */
final class OutreachSchedulingResult
{
    public function __construct(public readonly ?string $reason = null)
    {
    }
}
