<?php

namespace App\Library\GbpAutopilot\Grove;

/** "Schedule next month's posts for all my clients." */
final class BulkMonthOperation extends BulkOperation
{
    protected const OPERATION = 'month';

    public function description(): string
    {
        return 'Fill the next 30 days of Google posts for every eligible client, or one.';
    }
}
