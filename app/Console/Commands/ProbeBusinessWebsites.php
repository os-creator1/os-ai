<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Library\Insights\WebsiteProbe;
use Illuminate\Console\Command;

class ProbeBusinessWebsites extends Command
{
    protected $signature = 'insights:probe-websites';

    protected $description = 'Check that published business websites answer (off by default)';

    public function handle(WebsiteProbe $probe): int
    {
        if (! config('business_insights.enabled', false) || ! config('business_insights.uptime.enabled', false)) {
            $this->info('Website checks are disabled.');

            return self::SUCCESS;
        }

        $this->info('Checked ' . $probe->run() . ' website address(es).');

        return self::SUCCESS;
    }
}
