<?php

namespace App\Console\Commands;

use App\Jobs\Newsletters\ProcessNewsletter;
use App\Library\Newsletters\NewsletterService;
use Illuminate\Console\Command;

class DispatchDueNewsletters extends Command
{
    protected $signature = 'newsletters:dispatch-due';

    protected $description = 'Queue every confirmed newsletter whose scheduled time has come.';

    public function handle(NewsletterService $service): int
    {
        foreach ($service->dueIds() as $id) {
            ProcessNewsletter::dispatch($id);
        }

        return self::SUCCESS;
    }
}
