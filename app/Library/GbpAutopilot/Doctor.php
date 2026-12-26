<?php

namespace App\Library\GbpAutopilot;

use App\Jobs\GoogleBusinessProfile\SweepGoogleBusinessProfileRefreshes;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileOAuthConfig;
use App\Models\GbpPublishItem;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What stands between this server and working Google profile automation. Rows are [check, state, note] with state
 * OK, OFF (a feature deliberately off), WARN or PROBLEM. Reads settings and counts; writes and sends nothing.
 */
final class Doctor
{
    /** Scheduled work that must be registered; matched against each event's command or job name. */
    private const SCHEDULED = ['queue:work', 'ProcessGbpPublishing', 'PurgeExpiredGoogleBusinessProfileMirrors',
        'agency-seo:run plan', 'agency-seo:run sweep', 'agency-seo:run purge', 'agency-seo:run notices'];

    /** Written by the scheduler every minute (app/Console/Kernel.php). */
    public const HEARTBEAT = 'gbp:scheduler-heartbeat';

    /** `batch` is campaign sending, lowest priority: a long wait there is normal. */
    private const QUEUES = ['automation', 'default'];

    public function __construct(private readonly GoogleBusinessProfileOAuthConfig $oauth) {}

    /** @return array<string, list<array{0: string, 1: string, 2: string}>> */
    public function sections(): array
    {
        return [
            'Google sign-in' => $this->signIn(),
            'Switches' => $this->switches(),
            'Queue and scheduler' => $this->queue(),
            'Connections and authorizations' => $this->connections(),
            'Publishing and change notices' => $this->publishing(),
            'Retention' => $this->retention(),
        ];
    }

    private function signIn(): array
    {
        $set = fn (?string $v): array => $v === null ? ['PROBLEM', 'Missing'] : ['OK', 'Set'];

        return [
            ['OAuth client ID', ...$set($this->oauth->clientId())],
            ['OAuth client secret', ...$set($this->oauth->clientSecret())],
            ['Redirect address', $this->oauth->isUsable() ? 'OK' : 'PROBLEM', 'Must be exactly '.$this->oauth->expectedCallbackUrl()],
        ];
    }

    private function switches(): array
    {
        $on = fn (string $label, bool $value, string $offNote): array => [$label, $value ? 'OK' : 'OFF', $value ? 'On' : $offNote];
        $owners = (array) config('gbp_autopilot.autopilot.workspaces');
        $known = $owners === [] ? 0 : DB::table('workspaces')->whereIn('uid', $owners)->count();

        return [
            $on('Publishing posts, photos, replies', GbpPublisher::enabled(), 'Nothing is sent to Google'),
            $on('Profile changes', (bool) config('agency_seo.gbp_writes.enabled'), 'Hours, services and similar are not written'),
            $on('Autopilot', Authorizations::enabled(), 'Everyone approves each item'),
            ['Autopilot workspaces', $known < count($owners) ? 'PROBLEM' : ($owners === [] ? 'OFF' : 'OK'),
                $owners === [] ? 'None listed: nobody can use Autopilot' : $known.' of '.count($owners).' listed workspaces exist'],
            Authorizations::enabled() && ! ChangeNotices::enabled() ? ['Change notices', 'PROBLEM', 'Autopilot is on but runs nothing without them']
                : $on('Change notices', ChangeNotices::enabled(), 'Required before Autopilot runs'),
            $on('AI actions', (bool) config('gbp_autopilot.ai_actions.enabled'), 'The assistant cannot prepare Google work'),
            $on('Google totals in reports', (bool) config('gbp_autopilot.report.totals'), 'Off by policy'),
            $on('Google figures on public report link', (bool) config('gbp_autopilot.report.shared_link'), 'Off by policy'),
        ];
    }

    private function queue(): array
    {
        $driver = (string) config('queue.default');
        $events = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command.' '.(string) $e->description);
        $missing = array_values(array_filter(self::SCHEDULED, fn (string $name): bool => ! $events->contains(fn (string $e): bool => str_contains($e, $name))));
        $beat = Cache::get(self::HEARTBEAT);
        $stale = $beat === null || now()->timestamp - (int) $beat > 300;
        $tripped = (new SweepGoogleBusinessProfileRefreshes)->breakerTripped();
        $rows = [
            ['Scheduler running', $stale ? 'PROBLEM' : 'OK', $stale ? 'No tick in the last 5 minutes (allow a few minutes after a deploy)' : 'Ticked in the last 5 minutes'],
            ['Google circuit breaker', $tripped ? 'PROBLEM' : 'OK', $tripped ? 'Tripped: nothing is drafted or sent' : 'Not tripped'],
            ['Queue driver', $driver === 'sync' ? 'PROBLEM' : 'OK', $driver],
            ['Scheduled tasks', $missing === [] ? 'OK' : 'PROBLEM', $missing === [] ? 'All registered. Forge must run "php artisan schedule:run" every minute.' : 'Not registered: '.implode(', ', $missing)],
        ];
        if ($driver === 'database') {
            $jobs = DB::table((string) config('queue.connections.database.table', 'jobs'));
            $waiting = (clone $jobs)->whereIn('queue', self::QUEUES)->count();
            $oldest = (clone $jobs)->whereIn('queue', self::QUEUES)->whereNull('reserved_at')->where('available_at', '<=', now()->timestamp)->min('available_at');
            $age = $oldest === null ? 0 : (int) floor((now()->timestamp - (int) $oldest) / 60);
            $rows[] = ['Job queues', $age > 15 ? 'PROBLEM' : 'OK', $waiting.' waiting, oldest ready one '.$age.' min'.($age > 15 ? ': no worker is taking them' : '')];
        }
        if ($driver !== 'database' && $driver !== 'sync') {
            $rows[] = ['Job queues', 'WARN', 'Waiting jobs cannot be measured on this queue driver'];
        }
        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        $rows[] = ['Failed jobs, last 24h', $failed > 0 ? 'WARN' : 'OK', (string) $failed];

        return $rows;
    }

    private function connections(): array
    {
        $states = DB::table('business_google_connections')->where('product', 'business_profile')->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state');
        $verified = DB::table('business_google_locations')->where('has_voice_of_merchant', true)->count();
        $unverified = DB::table('business_google_locations')->count() - $verified;
        $live = DB::table('gbp_autopilot_authorizations')->whereNull('revoked_at');
        $expired = (clone $live)->where('expires_at', '<=', now())->count();
        $soon = (clone $live)->where('expires_at', '>', now())->where('expires_at', '<=', now()->addDays(30))->count();
        $active = (int) ($states['active'] ?? 0);
        $broken = (int) $states->sum() - $active;

        return [
            ['Google connections', $broken > 0 ? 'WARN' : 'OK', $active.' active, '.$broken.' needing sign-in or disconnected'],
            ['Chosen locations', $unverified > 0 ? 'WARN' : 'OK', $verified.' verified, '.$unverified.' not verified'],
            ['Autopilot authorizations', $expired + $soon > 0 ? 'WARN' : 'OK', (clone $live)->where('expires_at', '>', now())->count().' live, '.$soon.' expiring within 30 days, '.$expired.' expired'],
        ];
    }

    private function publishing(): array
    {
        $count = fn (string $status) => GbpPublishItem::query()->where('status', $status);
        $stuck = $count(GbpPublishItem::STATUS_APPROVED)->where('approved_at', '<', now()->subDay())->count();
        $failed = $count(GbpPublishItem::STATUS_FAILED)->where('updated_at', '>=', now()->subDays(7))->count();
        $unsent = DB::table('gbp_change_notices')->whereNull('sent_at');
        $overdue = (clone $unsent)->where('occurred_at', '<', now()->subHours(ChangeNotices::DEADLINE_HOURS))->count();

        return [
            ['Approved, waiting over a day', $stuck > 0 ? 'WARN' : 'OK', (string) $stuck],
            ['Failed in the last 7 days', $failed > 0 ? 'WARN' : 'OK', (string) $failed],
            ['Change notices unsent', $overdue > 0 ? 'PROBLEM' : 'OK', (clone $unsent)->count().' waiting, '.$overdue.' past 48 hours'],
        ];
    }

    private function retention(): array
    {
        $days = ProfileHistory::days();
        $rows = [['Retention limit', $days <= 30 ? 'OK' : 'PROBLEM', $days.' days']];
        foreach (['Profile copies' => ['gbp_profile_snapshots', 'captured_at', null], 'Change history' => ['gbp_profile_changes', 'detected_at', null],
            'Profile audits' => ['agency_seo_gbp_audits', 'fetched_at', null], 'Review excerpts' => ['gbp_publish_items', 'review_text_expires_at', 'review_excerpt']] as $label => [$table, $column, $only]) {
            $query = DB::table($table)->when($only !== null, fn ($q) => $q->whereNotNull($only));
            // One day of grace for the daily purge. Excerpts carry their own expiry time.
            $late = (clone $query)->where($column, '<', $only === null ? now()->subDays($days + 1) : now()->subDay())->count();
            $oldest = (clone $query)->min($column);
            $rows[] = [$label, $late > 0 ? 'PROBLEM' : 'OK', $late > 0 ? $late.' past their limit: the purge is not running'
                : ($oldest === null ? 'None stored' : (clone $query)->count().' rows, oldest '.Carbon::parse($oldest)->toDateString())];
        }
        $rows[] = ['Backups', 'WARN', 'Cannot be checked from here. See "Backups" in docs/seo/GBP-AUTOPILOT.md.'];

        return $rows;
    }
}
