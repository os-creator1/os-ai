<?php

namespace App\Console\Commands\OwnerApp;

use App\Library\OwnerApp\Notifications\OwnerNotificationDelivery;
use App\Library\OwnerApp\Notifications\OwnerNotificationDetector;
use Illuminate\Console\Command;

class NotifyOwnerCommand extends Command
{
    protected $signature = 'owner-app:notify';

    protected $description = 'Record new owner notifications and push the waiting ones';

    public function handle(OwnerNotificationDetector $detector, OwnerNotificationDelivery $delivery): int
    {
        if (! config('owner.enabled')) {
            return self::SUCCESS;
        }

        $added = $detector->run();
        // Resolved here only: with push off the transport is never needed.
        $sent = config('owner.push_enabled') ? $delivery->run() : 0;
        $this->info($added . ' new, ' . $sent . ' pushed.');

        return self::SUCCESS;
    }
}
