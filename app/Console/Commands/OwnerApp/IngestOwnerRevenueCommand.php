<?php

namespace App\Console\Commands\OwnerApp;

use App\Library\OwnerApp\Stats\RevenueIngestor;
use Illuminate\Console\Command;

class IngestOwnerRevenueCommand extends Command
{
    protected $signature = 'owner-app:ingest-revenue';

    protected $description = 'Record collected and failed subscription invoices from stored webhook events';

    public function handle(RevenueIngestor $ingestor): int
    {
        $this->info('Recorded ' . $ingestor->ingest() . ' invoice outcome(s).');

        return self::SUCCESS;
    }
}
