<?php

namespace App\Jobs\AgencySeo;

use App\Library\AgencySeo\TaskRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** One approved task. Retries are the task's own (with backoff, via the sweeper), so the job itself runs once. */
final class RunAgencySeoTask implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 110;

    public function __construct(public readonly int $taskId)
    {
        $this->onQueue('automation');
    }

    public function handle(TaskRunner $runner): void
    {
        $runner->run($this->taskId);
    }
}
