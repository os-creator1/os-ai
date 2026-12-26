<?php

namespace App\Library\Assistant\Tools\Support;

use App\Library\Assistant\AssistantActionRefused;

/** Anything that reaches the public or a customer is refused on a demo installation, as on the screens themselves. */
trait RefusesInDemo
{
    protected function refuseInDemo(): void
    {
        if (config('app.stage') === 'demo') {
            throw new AssistantActionRefused('demo', 'This is not available in demo mode.');
        }
    }
}
