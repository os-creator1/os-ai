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

    public int $timeout = 300;

    public function __construct(public readonly int $sessionId)
    {
    }

    /** False when the queue would hand a long read to a second worker before the first had finished. */
    public static function queueCanHoldIt(): bool
    {
        $retry = config('queue.connections.'.config('queue.default').'.retry_after');

        return config('queue.default') === 'sync' || $retry === null || (int) $retry > (new self(0))->timeout;
    }

    /** A job that was stopped (time, memory) says so at once, so the owner can retry instead of waiting. */
    public function failed(?\Throwable $e): void
    {
        \App\Models\GuidedSetupSource::query()->where('session_id', $this->sessionId)->where('status', 'working')
            ->update(['status' => 'failed', 'error_code' => 'stopped', 'updated_at' => now()]);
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
