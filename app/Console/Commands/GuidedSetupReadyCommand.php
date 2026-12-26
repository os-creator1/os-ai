<?php

namespace App\Console\Commands;

use App\Library\GuidedSetup\Readiness;
use Illuminate\Console\Command;

class GuidedSetupReadyCommand extends Command
{
    protected $signature = 'guided-setup:ready';

    protected $description = 'Check, without changing anything, whether this server is ready for guided setup';

    public function handle(Readiness $readiness): int
    {
        $rows = $readiness->checks();
        $this->table(['Area', 'Check', 'State', 'Detail'], array_map(fn (array $r) => [$r['area'], $r['check'], strtoupper($r['state']), $r['detail']], $rows));
        $failed = count(array_filter($rows, fn (array $r) => $r['state'] === Readiness::FAIL));

        if ($failed > 0) {
            $this->error("{$failed} thing(s) to put right before switching guided setup on.");

            return self::FAILURE;
        }

        $this->info('Ready. Anything marked WARN only limits an optional part.');

        return self::SUCCESS;
    }
}
