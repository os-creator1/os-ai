<?php

namespace App\Console\Commands;

use App\Library\AgencySeo\Permissions;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\GeoSchedule;
use App\Library\AgencySeo\ReportDelivery;
use App\Library\AgencySeo\MonthlyReports;
use App\Library\AgencySeo\ScheduledPlanner;
use App\Library\AgencySeo\TaskRunner;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The Agency SEO scheduler entry points: `plan` (queue due clients), `sweep` (retries, verification), `reports`. */
class AgencySeoRun extends Command
{
    protected $signature = 'agency-seo:run {step : plan, sweep, reports, scans, deliver, purge or notices}';

    protected $description = 'Agency SEO automation: queue due client refreshes, run due tasks, or prepare monthly reports';

    public function handle(): int
    {
        return match ($this->argument('step')) {
            'plan' => $this->done(app(ScheduledPlanner::class)->queueDue().' client refreshes queued.'),
            'sweep' => $this->done(app(TaskRunner::class)->sweep().' due tasks checked.'),
            'reports' => $this->done($this->reports().' monthly reports prepared.'),
            'scans' => $this->done(app(GeoSchedule::class)->runDue().' scheduled map scans bought.'),
            'deliver' => $this->done(app(ReportDelivery::class)->deliver().' reports emailed.'),
            'purge' => $this->done((app(\App\Library\GbpAutopilot\ProfileHistory::class)->purge()
                // Also here, so review text still expires while publishing is switched off.
                + app(\App\Library\GbpPublishing\GbpPublisher::class)->purgeReviewText()).' expired Google records removed.'),
            'notices' => $this->done($this->notices().' change notices emailed.'),
            default => self::INVALID,
        };
    }

    private function done(string $message): int
    {
        $this->info($message);

        return self::SUCCESS;
    }

    /** Last month's report for every managed client. Preparing is free and sends nothing. */
    private function notices(): int
    {
        $notices = app(\App\Library\GbpAutopilot\ChangeNotices::class);
        $notices->collect();

        return $notices->send();
    }

    private function reports(): int
    {
        $context = app(AgencySeoContext::class);
        $month = now()->subMonthNoOverflow()->startOfMonth();
        $built = 0;

        foreach (DB::table('agency_client_workspace_relationships')->where('status', 'active')->distinct()->pluck('agency_workspace_id') as $id) {
            $agency = Workspace::query()->find($id);
            if ($agency === null || ! $context->eligible($agency)) {
                continue;
            }
            foreach (app(AgencySeoBoard::class)->businesses($agency) as $business) {
                if ($context->paused((int) $agency->id, (int) $business->id)
                    || $context->decision((int) $agency->id, (int) $business->id, 'reports') === Permissions::DISABLED) {
                    continue;
                }
                try {
                    app(MonthlyReports::class)->build($agency, $business, $month);
                    $built++;
                } catch (Throwable $e) {
                    Log::warning('Agency SEO report failed for one client.', ['business_id' => $business->id, 'exception' => $e::class]);
                }
            }
        }

        return $built;
    }
}
