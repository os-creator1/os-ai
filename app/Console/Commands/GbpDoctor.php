<?php

namespace App\Console\Commands;

use App\Library\GbpAutopilot\Doctor;
use Illuminate\Console\Command;

/**
 * Read-only readiness check for Google Business Profile automation: settings, counts and ages only. No credential,
 * business name, email or Google content is printed, and Google is never called. `agency-seo:doctor` includes this.
 */
class GbpDoctor extends Command
{
    protected $signature = 'gbp:doctor';

    protected $description = 'Read-only check of Google Business Profile automation readiness (no secrets, no Google calls).';

    public function handle(Doctor $doctor): int
    {
        $problems = 0;
        foreach ($doctor->sections() as $title => $rows) {
            $this->line('');
            $this->info($title);
            $this->table(['Check', 'State', 'Note'], $rows);
            $problems += count(array_filter($rows, fn (array $r): bool => $r[1] === 'PROBLEM'));
        }
        $this->line($problems === 0 ? 'No problems found.' : $problems.' problem(s) found.');

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }
}
