<?php

namespace App\Jobs\Automation\Calling;

use App\Library\Automation\Calling\AutomationCallCoordinator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Delayed: an invitation nobody accepted lapses, the lead stays uncalled, the outcome is recorded. No worker waits in between. */
class ExpireAutomationCallAttempt implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $attemptId)
    {
    }

    public function handle(AutomationCallCoordinator $coordinator): void
    {
        $coordinator->expire($this->attemptId);
    }
}
