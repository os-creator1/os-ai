<?php

namespace App\Library\Automation\Workflow\Runtime;

use Carbon\CarbonInterface;

/** One staff alert this user may see in the bell right now (StaffAlertActivityReader). */
final class StaffAlertActivityItem
{
    public function __construct(
        public readonly string $notificationId,
        public readonly string $businessName,
        public readonly string $message,
        public readonly string $url,
        public readonly int $businessId = 0,
        public readonly CarbonInterface $createdAt,
    ) {
    }
}
