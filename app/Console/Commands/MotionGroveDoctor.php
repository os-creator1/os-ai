<?php

namespace App\Console\Commands;

use App\Library\Diagnostics\MotionGroveDoctor as Doctor;
use Illuminate\Console\Command;

/**
 * The one production readiness report. Read-only: no write, no provider call, no secret or customer record printed.
 * Exit status 1 when any check is FAIL.
 */
class MotionGroveDoctor extends Command
{
    protected $signature = 'motiongrove:doctor {--json : machine-readable output} {--problems : only WARNING, FAIL and UNKNOWN rows}';

    protected $description = 'Read-only production readiness report for every MotionGrove feature';

    public function handle(Doctor $doctor): int
    {
        // Reading the schedule writes a "cron has run" marker (app/Console/Kernel.php); a report must not claim that.
        $marker = storage_path('cronJobAvailable');
        $had = file_exists($marker);
        try {
            $rows = $doctor->run();
        } finally {
            if (! $had && file_exists($marker)) {
                @unlink($marker);
            }
        }

        $summary = array_replace(array_fill_keys([Doctor::PASS, Doctor::WARNING, Doctor::FAIL, Doctor::DISABLED, Doctor::UNKNOWN], 0), array_count_values(array_column($rows, 'status')));
        $status = $summary[Doctor::FAIL] > 0 ? self::FAILURE : self::SUCCESS;
        if ($this->option('problems')) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => in_array($r['status'], [Doctor::WARNING, Doctor::FAIL, Doctor::UNKNOWN], true)));
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode(['schema' => 1, 'generated_at' => now()->toIso8601String(), 'summary' => $summary, 'checks' => $rows],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $status;
        }

        $section = null;
        foreach ($rows as $row) {
            if ($row['section'] !== $section) {
                $section = $row['section'];
                $this->newLine();
                $this->line("<options=bold>{$section}</>");
            }
            $colour = ['PASS' => 'green', 'WARNING' => 'yellow', 'FAIL' => 'red', 'DISABLED' => 'gray', 'UNKNOWN' => 'magenta'][$row['status']];
            $this->line(sprintf('  <fg=%s>%-8s</> %s: %s', $colour, $row['status'], $row['check'], $row['detail']));
            if ($row['fix'] !== '' && in_array($row['status'], [Doctor::WARNING, Doctor::FAIL, Doctor::UNKNOWN, Doctor::DISABLED], true)) {
                $this->line('           → '.$row['fix']);
            }
        }
        $this->newLine();
        $this->line(implode('  ', array_map(fn (string $k, int $v): string => "{$k}: {$v}", array_keys($summary), $summary)));

        return $status;
    }
}
