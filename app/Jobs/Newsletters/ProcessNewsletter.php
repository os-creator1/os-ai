<?php

namespace App\Jobs\Newsletters;

use App\Library\Newsletters\NewsletterService;
use App\Models\Newsletter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one batch of a confirmed issue on the configured queue, then queues the next batch
 * while recipients are still waiting. Re-running it is harmless: the claim is atomic and
 * every recipient is idempotent through the Business Email ledger.
 */
class ProcessNewsletter implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 110;

    public function __construct(public readonly int $newsletterId)
    {
        $this->onQueue('default');
    }

    public function handle(NewsletterService $service): void
    {
        $newsletter = $service->dispatch($this->newsletterId);

        if ($newsletter !== null && $newsletter->status === Newsletter::STATUS_SENDING && $service->hasPending($newsletter)) {
            self::dispatch($this->newsletterId);
        }
    }
}
