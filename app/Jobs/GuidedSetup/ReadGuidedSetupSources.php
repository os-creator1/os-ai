<?php

namespace App\Jobs\GuidedSetup;

use App\Library\GuidedSetup\Discovery\DiscoveryRunner;
use App\Models\GuidedSetupSession;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class ReadGuidedSetupSources implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly int $sessionId)
    {
    }

    public function handle(DiscoveryRunner $runner): void
    {
        $session = GuidedSetupSession::query()->find($this->sessionId);

        // The switch may have been turned off since the job was queued.
        if ($session !== null && config('guided_setup.enabled') && $session->status !== GuidedSetupSession::ABANDONED) {
            $runner->run($session);
        }
    }
}
