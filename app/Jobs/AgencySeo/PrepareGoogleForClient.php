<?php

namespace App\Jobs\AgencySeo;

use App\Library\GbpAutopilot\BulkPrepare;
use App\Library\GbpAutopilot\BulkRuns;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One client of an all-client Google preparation. Authority and eligibility are checked again when it runs. */
final class PrepareGoogleForClient implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 110;

    /** @param  array<string, mixed>  $args */
    public function __construct(
        public readonly string $run,
        public readonly int $agencyWorkspaceId,
        public readonly int $actorId,
        public readonly string $operation,
        public readonly string $businessUid,
        public readonly array $args,
    ) {
        $this->onQueue('automation');
    }

    public function handle(BulkPrepare $bulk, BulkRuns $runs): void
    {
        $agency = Workspace::query()->find($this->agencyWorkspaceId);
        $actor = User::query()->find($this->actorId);
        $row = ['status' => 'skipped', 'note' => 'No longer your client.', 'tasks' => []];
        try {
            if ($agency !== null && $actor !== null) {
                $row = $bulk->run($actor, $agency, $this->operation, [$this->businessUid], $this->args, true)[0] ?? $row;
            }
        } catch (Throwable $e) {
            Log::warning('Google bulk preparation failed for one client.', ['run' => $this->run, 'exception' => $e::class]);
            $row = ['status' => 'failed', 'note' => 'It could not be prepared. Try this client again.', 'tasks' => []];
        }
        $runs->finished($this->agencyWorkspaceId, $this->run, $this->businessUid, $row);
    }

    public function failed(?Throwable $e): void
    {
        app(BulkRuns::class)->finished($this->agencyWorkspaceId, $this->run, $this->businessUid,
            ['status' => 'failed', 'note' => 'It took too long. Try this client again.', 'tasks' => []]);
    }
}
