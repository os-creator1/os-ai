<?php

namespace App\Console\Commands\OwnerApp;

use App\Library\OwnerApp\Grants\TemporaryGrants;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireOwnerGrantsCommand extends Command
{
    protected $signature = 'owner-app:sweep';

    protected $description = 'End expired Owner app temporary access and record the scheduler heartbeat';

    public function handle(TemporaryGrants $grants): int
    {
        DB::table('owner_heartbeats')->updateOrInsert(['name' => 'scheduler'], ['beat_at' => now()]);
        $this->info('Ended ' . $grants->expireDue() . ' expired grant(s).');

        return self::SUCCESS;
    }
}
