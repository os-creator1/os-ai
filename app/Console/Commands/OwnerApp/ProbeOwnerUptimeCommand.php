<?php

namespace App\Console\Commands\OwnerApp;

use App\Enums\Website\WebsiteDomainStatus;
use App\Library\OwnerApp\Health\UptimeProbe;
use App\Models\WebsiteDomain;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProbeOwnerUptimeCommand extends Command
{
    protected $signature = 'owner-app:probe-uptime';

    protected $description = 'Check that active customer domains are answering';

    public function handle(UptimeProbe $probe): int
    {
        if (! config('owner.uptime_probe_enabled')) {
            $this->info('Uptime probe is disabled (OWNER_APP_UPTIME_PROBE_ENABLED).');

            return self::SUCCESS;
        }

        // Least recently checked first, a bounded number per run, so a slow site cannot stall the schedule.
        $domains = WebsiteDomain::query()->where('status', WebsiteDomainStatus::Active->value)
            ->leftJoin('owner_uptime_checks', 'owner_uptime_checks.website_domain_id', '=', (new WebsiteDomain)->getTable() . '.id')
            ->orderBy('owner_uptime_checks.checked_at')->limit(50)
            ->get([(new WebsiteDomain)->getTable() . '.id', 'domain', 'failures', 'down_since']);

        foreach ($domains as $domain) {
            $failures = $probe->up((string) $domain->domain) ? 0 : (int) $domain->failures + 1;
            DB::table('owner_uptime_checks')->updateOrInsert(['website_domain_id' => $domain->id], [
                'failures' => $failures,
                // Down after two misses in a row, so one dropped request is not an outage.
                'down_since' => $failures >= 2 ? ($domain->down_since ?? now()) : null,
                'checked_at' => now(),
            ]);
        }

        $this->info('Checked ' . $domains->count() . ' domain(s).');

        return self::SUCCESS;
    }
}
