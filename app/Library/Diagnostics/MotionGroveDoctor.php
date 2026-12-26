<?php

namespace App\Library\Diagnostics;

use App\Library\Ai\Providers\OpenAiCompletionClient;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientSetupNeeds;
use App\Library\Assistant\Rollout\Rollout;
use App\Library\Business\BusinessLocaleOptions;
use App\Library\GbpAutopilot\Doctor as GbpDoctor;
use App\Library\GuidedSetup\Readiness as GuidedReadiness;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\PlatformOwner\AccountDeletion\AccountRecordGraph;
use App\Library\PlatformOwner\AccountDeletion\ProtectedAccountRecords;
use App\Library\PlatformOwner\PlatformProviderReadiness;
use App\Library\Seo\SeoConfig;
use App\Models\Workspace;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * One read-only answer to "what still stands between this server and each feature?" (php artisan motiongrove:doctor).
 * It gathers the existing diagnostics rather than repeating them, reads settings, counts and ages only, calls no
 * provider, and never returns a secret, a name or any customer record.
 */
final class MotionGroveDoctor
{
    public const PASS = 'PASS';

    public const WARNING = 'WARNING';

    public const FAIL = 'FAIL';

    public const DISABLED = 'DISABLED';

    public const UNKNOWN = 'UNKNOWN';

    /** @var list<array{section: string, check: string, status: string, detail: string, fix: string}> */
    private array $rows = [];

    private string $section = '';

    /** @return list<array{section: string, check: string, status: string, detail: string, fix: string}> */
    public function run(): array
    {
        $this->rows = [];
        foreach ([
            'Database' => $this->database(...),
            'PHP' => $this->php(...),
            'Scheduler, queue and Google publishing' => $this->queueAndGbp(...),
            'Cache and storage' => $this->cacheAndStorage(...),
            'External providers' => $this->providers(...),
            'AI provider and budgets' => $this->ai(...),
            'Grove AI and AI Workspace' => $this->grove(...),
            'Agency SEO' => $this->agencySeo(...),
            'SEO data (DataForSEO)' => $this->dataForSeo(...),
            'Business Intelligence' => $this->insights(...),
            'Guided onboarding and OCR' => $this->guided(...),
            'Owner application' => $this->ownerApp(...),
            'Account deletion' => $this->deletion(...),
            'Currencies' => $this->currencies(...),
            'Feature dependencies' => $this->dependencies(...),
        ] as $section => $check) {
            $this->section = $section;
            try {
                $check();
            } catch (Throwable $e) {
                // The class only: a message can carry SQL values.
                $this->add('Section could not be read', self::UNKNOWN, $e::class, 'Fix the Database and PHP rows first, then run again. Details are in storage/logs.');
                report($e);
            }
        }

        return $this->rows;
    }

    private function add(string $check, string $status, string $detail, string $fix = ''): void
    {
        $this->rows[] = ['section' => $this->section, 'check' => $check, 'status' => $status, 'detail' => $detail,
            'fix' => in_array($status, [self::PASS, self::DISABLED], true) && $fix === '' ? '' : $fix];
    }

    private function flag(string $check, bool $on, string $env, string $onDetail = 'On', string $offDetail = 'Off'): void
    {
        $this->add($check, $on ? self::PASS : self::DISABLED, $on ? $onDetail : $offDetail, $on ? '' : "Set {$env}=true when you are ready.");
    }

    private function database(): void
    {
        DB::select('select 1');
        $this->add('Connection', self::PASS, 'Reachable ('.DB::connection()->getDriverName().')');

        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            $this->add('Migrations', self::FAIL, 'The migrations table is missing.', 'php artisan migrate --force');

            return;
        }
        $files = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));
        $pending = array_diff(array_keys($files), $migrator->getRepository()->getRan());
        $this->add('Migrations', $pending === [] ? self::PASS : self::FAIL,
            $pending === [] ? count($files).' applied, none pending' : count($pending).' pending, first: '.reset($pending),
            $pending === [] ? '' : 'The Forge release script runs migrations; redeploy, or run php artisan migrate --force.');
    }

    private function php(): void
    {
        $required = (array) (json_decode((string) file_get_contents(base_path('composer.json')), true)['require'] ?? []);
        $extensions = array_map(fn (string $k): string => substr($k, 4), array_filter(array_keys($required), fn (string $k): bool => str_starts_with($k, 'ext-')));
        $extensions = array_unique(array_merge($extensions, ['bcmath', 'pdo_mysql', 'xmlreader']));
        $missing = array_values(array_filter($extensions, fn (string $e): bool => ! extension_loaded($e)));
        $this->add('Required extensions (command line)', $missing === [] ? self::PASS : self::FAIL,
            $missing === [] ? count($extensions).' loaded' : 'Missing: '.implode(', ', $missing),
            $missing === [] ? '' : 'Install the matching php packages, then restart PHP-FPM and the workers.');
    }

    private function queueAndGbp(): void
    {
        $googleWanted = config('agency_seo.gbp_writes.enabled') || config('google_business_profile.publishing.enabled') || config('gbp_autopilot.autopilot.enabled')
            || DB::table('business_google_connections')->exists();
        $map = ['OK' => self::PASS, 'WARN' => self::WARNING, 'PROBLEM' => self::FAIL, 'OFF' => self::DISABLED];
        foreach (app(GbpDoctor::class)->sections() as $title => $rows) {
            foreach ($rows as [$check, $state, $note]) {
                $status = $map[$state] ?? self::UNKNOWN;
                // Nothing Google is switched on or connected yet: missing credentials are not a fault.
                if ($title === 'Google sign-in' && $status === self::FAIL && ! $googleWanted) {
                    $status = self::DISABLED;
                }
                $this->add($title.': '.$check, $status, $note, in_array($status, [self::FAIL, self::WARNING], true) ? $this->gbpFix($check) : '');
            }
        }

        $connection = (string) config('queue.default');
        $retry = config("queue.connections.{$connection}.retry_after");
        if (config("queue.connections.{$connection}.driver") !== 'sync' && $retry !== null) {
            // 120s is the scheduled worker's --timeout (app/Console/Kernel.php).
            $this->add('Queue retry_after above worker timeout', $retry > 120 ? self::PASS : self::FAIL, "retry_after {$retry}s, worker timeout 120s",
                $retry > 120 ? '' : 'Raise retry_after for this connection above the longest job, or a running job is started twice.');
        }
    }

    private function gbpFix(string $check): string
    {
        return match (true) {
            str_contains($check, 'Scheduler') || str_contains($check, 'Scheduled') => 'Forge → Scheduler: run "php artisan schedule:run" every minute from the current release.',
            str_contains($check, 'Queue') || str_contains($check, 'Job') => 'Set QUEUE_CONNECTION=database (or redis) and keep the scheduler or a worker daemon running.',
            str_contains($check, 'OAuth') || str_contains($check, 'Redirect') => 'Set GOOGLE_BUSINESS_PROFILE_CLIENT_ID, _CLIENT_SECRET and _REDIRECT (docs/deploy/MOTIONGROVE-INTEGRATION.md).',
            str_contains($check, 'Failed jobs') => 'php artisan queue:failed shows what failed.',
            default => 'See docs/seo/GBP-AUTOPILOT.md, or run php artisan gbp:doctor.',
        };
    }

    private function cacheAndStorage(): void
    {
        $store = (string) config('cache.default');
        $driver = (string) config("cache.stores.{$store}.driver");
        $status = in_array($driver, ['array', 'null'], true) ? self::FAIL : ($driver === 'file' ? self::WARNING : self::PASS);
        $this->add('Shared cache', $status, "{$store} ({$driver})".($driver === 'file' ? ': locks and heartbeats work on one server only' : ''),
            $status === self::PASS ? '' : 'On more than one server set CACHE_DRIVER=redis or database. One server with "file" is workable.');

        foreach (['storage/app' => storage_path('app'), 'storage/framework' => storage_path('framework'), 'storage/logs' => storage_path('logs'),
            'bootstrap/cache' => base_path('bootstrap/cache')] as $name => $path) {
            $ok = is_dir($path) && is_writable($path);
            $this->add($name, $ok ? self::PASS : self::FAIL, $ok ? 'writable by this user' : 'missing or not writable',
                $ok ? '' : 'Fix ownership so the forge user can write it, then run this as the same user.');
        }
        $free = @disk_free_space(storage_path());
        $this->add('Free disk space', $free === false ? self::UNKNOWN : ($free > 2 * 1024 ** 3 ? self::PASS : self::WARNING),
            $free === false ? 'cannot be read' : round($free / 1024 ** 3, 1).' GB', 'Free space or enlarge the disk.');
    }

    private function providers(): void
    {
        foreach (app(PlatformProviderReadiness::class)->all() as $p) {
            $status = match ($p['state']) {
                PlatformProviderReadiness::CONNECTED => self::PASS,
                PlatformProviderReadiness::NOT_CONFIGURED => self::DISABLED,
                default => $p['key'] === 'stripe' ? self::FAIL : self::WARNING,
            };
            $this->add($p['name'], $status, $p['detail'] ?? ($status === self::PASS ? 'Configured (not contacted)' : 'Not configured'),
                $status === self::PASS || $status === self::DISABLED ? '' : 'Complete the named variables in the Forge environment, then php artisan config:cache.');
        }
    }

    private function ai(): void
    {
        $active = (bool) config('services.openai.active');
        $key = filled(config('services.openai.api_key'));
        $this->add('OpenAI', $active ? ($key ? self::PASS : self::FAIL) : self::DISABLED,
            $active ? ($key ? 'Active and a key is set (not contacted)' : 'Active without a key') : 'OPENAI_ACTIVE is off: every AI feature refuses or uses templates',
            $active && ! $key ? 'Set OPENAI_API_KEY.' : ($active ? '' : 'Set OPENAI_ACTIVE=true and OPENAI_API_KEY when you want AI.'));

        $retiring = [];
        foreach ((array) config('ai.routes') as $name => $route) {
            $on = OpenAiCompletionClient::retiresOn((string) ($route['model'] ?? ''));
            if ($on !== null) {
                $retiring[$name] = $on;
            }
        }
        if ($retiring === []) {
            $this->add('Model retirement', self::PASS, 'No route uses a model with an announced shutdown date');
        } else {
            $date = Carbon::parse(min($retiring));
            $days = (int) now()->startOfDay()->diffInDays($date, false);
            $this->add('Model retirement', $days <= 0 ? self::FAIL : self::WARNING,
                count($retiring).' routes ('.implode(', ', array_keys($retiring)).') use models that shut down on '.$date->toDateString().($days > 0 ? " ({$days} days)" : ''),
                'Set AI_ROUTE_<ROUTE>_MODEL with its price variables and raise PRICE_VERSION (docs/seo/AGENCY-SEO-IMPLEMENTATION.md, section 4).');
        }

        $cap = (int) config('ai.platform.monthly_cap_microusd', 0);
        $this->add('Platform AI budget', $cap > 0 ? self::PASS : self::UNKNOWN,
            $cap > 0 ? '$'.number_format($cap / 1_000_000, 2).' a month for platform work; accounts have their own plan caps' : 'Zero: platform AI work is refused');
    }

    private function grove(): void
    {
        $workspace = (bool) config('ai_workspace.enabled');
        $api = (bool) config('grove.api_enabled');
        $this->flag('AI Workspace', $workspace, 'AI_WORKSPACE_ENABLED', 'On', 'Off: Classic workspace only');
        $this->flag('Grove conversation and action API', $api, 'GROVE_API_ENABLED');

        $rows = DB::table('grove_rollouts')->get();
        $killed = (bool) config('grove.kill_switch') || $rows->contains(fn ($r): bool => $r->module === Rollout::ALL && ! $r->enabled);
        $this->add('Emergency stop', $killed ? self::WARNING : self::PASS, $killed ? 'ON: no assistant action can run' : 'Off',
            $killed ? 'php artisan grove:rollout resume (and unset GROVE_KILL_SWITCH).' : '');

        $everyone = $rows->where('workspace_id', 0)->where('enabled', true)->where('module', '!=', Rollout::ALL);
        $accounts = $rows->where('workspace_id', '!=', 0)->where('enabled', true)->pluck('workspace_id')->unique()->count();
        $configured = (array) config('grove.enabled_modules');
        $any = $everyone->isNotEmpty() || $accounts > 0 || $configured !== [];
        $this->add('New action modules', $any ? self::PASS : self::DISABLED,
            $any ? $everyone->count().' modules on for a share of everyone, '.$accounts.' accounts chosen individually'.($configured !== [] ? ', from GROVE_ENABLED_MODULES: '.implode(', ', $configured) : '')
                : 'No module switched on; the original Home assistant tools only',
            $any ? '' : 'php artisan grove:rollout enable <module|all> --workspace=<uid>');
        $disabled = (array) config('grove.disabled_modules');
        if ($disabled !== []) {
            $this->add('Modules forced off', self::WARNING, implode(', ', $disabled), 'Remove from GROVE_DISABLED_MODULES if that was not intended.');
        }
        $this->flag('Platform-owner assistant actions', (bool) config('grove.owner_actions_enabled'), 'GROVE_OWNER_ACTIONS_ENABLED');
    }

    private function agencySeo(): void
    {
        $this->flag('AI drafting (paid)', (bool) config('agency_seo.ai_content.enabled'), 'AGENCY_SEO_AI_CONTENT_ENABLED', 'On', 'Off: free template drafts');
        $this->flag('Keyword and competitor research (paid)', (bool) config('agency_seo.research.enabled'), 'AGENCY_SEO_RESEARCH_ENABLED');
        $this->flag('Map grid scans (paid)', (bool) config('agency_seo.geo_grid.enabled'), 'AGENCY_SEO_GEO_GRID_ENABLED');
        $this->flag('Report email', (bool) config('agency_seo.report_email.enabled'), 'AGENCY_SEO_REPORT_EMAIL_ENABLED', 'On', 'Off: reports are prepared and downloadable, not emailed');

        $context = app(AgencySeoContext::class);
        $ids = DB::table('agency_client_workspace_relationships')->where('status', 'active')->distinct()->pluck('agency_workspace_id');
        if ($ids->isEmpty()) {
            $this->add('Linked agency clients', self::DISABLED, 'No agency has a linked client', 'Link clients to the agency (Platform Owner → account → assign to agency).');

            return;
        }

        $agencies = $eligible = $paused = $clients = $ready = $approvedPresets = $policies = 0;
        $needs = [];
        foreach ($ids as $id) {
            if (($agency = Workspace::query()->find($id)) === null) {
                continue;
            }
            $agencies++;
            if (! $context->eligible($agency)) {
                continue;
            }
            $eligible++;
            $settings = $context->settings((int) $id);
            $paused += ($settings->paused_at !== null || ! $settings->automation_enabled) ? 1 : 0;
            $policies += $settings->preset_policy === null ? 0 : 1;
            foreach (app(AgencySeoBoard::class)->businesses($agency) as $business) {
                $clients++;
                $missing = app(ClientSetupNeeds::class)->for($business)['needs'];
                $ready += $missing === [] ? 1 : 0;
                foreach ($missing as $item) {
                    $needs[$item] = ($needs[$item] ?? 0) + 1;
                }
                $approvedPresets += $context->clientSettings((int) $id, (int) $business->id)->preset === null ? 0 : 1;
            }
        }

        $this->add('Eligible agencies', $eligible > 0 ? self::PASS : self::FAIL, "{$eligible} of {$agencies} with linked clients",
            $eligible > 0 ? '' : 'The agency needs an active plan with client management (Platform Owner → the account).');
        if ($paused > 0) {
            $this->add('Paused agencies', self::WARNING, "{$paused} paused or automation off", 'Agency → Client SEO → Automation.');
        }
        $this->add('Clients discovered', $clients > 0 ? self::PASS : self::WARNING, (string) $clients, $clients > 0 ? '' : 'Check the client links are active.');
        $this->add('Clients with nothing missing', $clients === 0 ? self::UNKNOWN : ($ready === $clients ? self::PASS : self::WARNING), "{$ready} of {$clients}",
            $ready === $clients ? '' : 'php artisan agency-seo:doctor lists what each client still needs.');
        arsort($needs);
        foreach ($needs as $item => $count) {
            $this->add('Clients missing: '.$item, self::WARNING, "{$count} of {$clients}", str_contains($item, 'Google') || in_array($item, ['Search Console', 'Analytics'], true)
                ? 'The client or agency signs in with Google from the client screen.' : 'Add it to the client\'s business details or website.');
        }
        $this->add('Clients on a paid-work preset', $approvedPresets > 0 ? self::PASS : self::DISABLED, "{$approvedPresets} of {$clients}",
            $approvedPresets > 0 ? '' : 'Client SEO → Presets: choose clients, preview cost, activate. Nothing is bought without it.');
        $this->add('Automatic preset for new clients', $policies > 0 ? self::PASS : self::DISABLED, "{$policies} of {$eligible} agencies",
            $policies > 0 ? '' : 'Client SEO → Presets → new clients, with per-client and total maximums.');
    }

    private function dataForSeo(): void
    {
        $seo = app(SeoConfig::class);
        $wanted = $seo->rankTrackingEnabled() || config('agency_seo.research.enabled') || config('agency_seo.geo_grid.enabled');
        $login = filled(config('seo.rank_tracking.dataforseo.login'));
        $password = filled(config('seo.rank_tracking.dataforseo.password'));
        $this->add('Credentials', $login && $password ? self::PASS : ($wanted ? self::FAIL : self::DISABLED),
            $login && $password ? 'Login and password set (not contacted)' : 'Not set',
            $login && $password ? '' : 'Set DATAFORSEO_LOGIN and DATAFORSEO_PASSWORD.');
        $this->flag('Rank tracking (paid)', $seo->rankTrackingEnabled(), 'SEO_RANK_TRACKING_ENABLED');
        $cities = DB::table('seo_rank_locations')->count();
        $this->add('Search areas loaded', $cities > 0 ? self::PASS : ($wanted ? self::FAIL : self::DISABLED), (string) $cities,
            $cities > 0 ? '' : 'Run php artisan seo:rank-sync-locations once (a free DataForSEO list call).');
        $this->add('Platform monthly ceiling', self::PASS, 'Per agency $'.number_format($seo->rankWorkspaceMonthlyCapMicros() / 1_000_000, 2)
            .', all accounts $'.number_format($seo->rankGlobalMonthlyCapMicros() / 1_000_000, 2));
    }

    private function insights(): void
    {
        $on = (bool) config('business_insights.enabled');
        $this->flag('Business Intelligence', $on, 'BUSINESS_INSIGHTS_ENABLED');
        $this->flag('Website uptime checks', (bool) config('business_insights.uptime.enabled'), 'BUSINESS_INSIGHTS_UPTIME_ENABLED');
    }

    private function guided(): void
    {
        $on = (bool) config('guided_setup.enabled');
        $this->flag('Guided onboarding', $on, 'GUIDED_SETUP_ENABLED');
        $map = [GuidedReadiness::OK => self::PASS, GuidedReadiness::WARN => self::WARNING, GuidedReadiness::FAIL => self::FAIL];
        foreach (app(GuidedReadiness::class)->checks() as $row) {
            if ($row['area'] === 'Switches') {
                continue;
            }
            $status = $map[$row['state']] ?? self::UNKNOWN;
            if (! $on && $status === self::FAIL) {
                $status = self::WARNING;
            }
            $this->add($row['area'].': '.$row['check'], $status, $row['detail'],
                $status === self::PASS ? '' : 'php artisan guided-setup:ready; docs/onboarding/GUIDED-SETUP.md.');
        }
    }

    private function ownerApp(): void
    {
        $on = (bool) config('owner.enabled');
        $this->flag('Owner API', $on, 'OWNER_APP_ENABLED', 'On', 'Off: every /api/owner/v1 route answers 404');
        $grants = DB::table('owner_app_grants')->whereNull('revoked_at')->count();
        $this->add('Administrators granted access', $grants > 0 ? self::PASS : ($on ? self::WARNING : self::DISABLED), (string) $grants,
            $grants > 0 ? '' : 'php artisan owner-app:access grant <your admin email>');
        $devices = DB::table('owner_app_devices')->whereNull('revoked_at')->count();
        $this->add('Registered phones', $devices > 0 ? self::PASS : self::DISABLED, (string) $devices,
            $devices > 0 ? '' : 'php artisan owner-app:access code <your admin email>, then sign in on the phone.');
        $beat = DB::table('owner_heartbeats')->where('name', 'scheduler')->value('beat_at');
        $fresh = $beat !== null && Carbon::parse($beat)->gt(now()->subMinutes(5));
        $this->add('Temporary access expiry sweep', $fresh ? self::PASS : ($beat === null ? self::UNKNOWN : self::FAIL),
            $beat === null ? 'Never ran' : 'Last ran '.Carbon::parse($beat)->toIso8601String(), $fresh ? '' : 'Needs the Forge scheduler (owner-app:sweep, every minute).');
        $this->flag('Phone push alerts', (bool) config('owner.push_enabled') && (bool) config('mobile.push.enabled'),
            'OWNER_APP_PUSH_ENABLED and MOBILE_PUSH_ENABLED');
    }

    private function deletion(): void
    {
        $reachable = app(AccountRecordGraph::class)->reachableTables();
        $declared = array_merge(array_keys(ProtectedAccountRecords::retainedByReference()), array_keys(ProtectedAccountRecords::ownedByReference()));
        $tables = array_values(array_unique(array_column(DB::select(
            "select table_name as t from information_schema.columns where table_schema = ? and column_name in ('workspace_id', 'business_id')",
            [DB::connection()->getDatabaseName()]), 't')));
        $uncovered = array_values(array_diff($tables, $reachable, $declared));
        $this->add('Tables holding account data', $uncovered === [] ? self::PASS : self::FAIL,
            $uncovered === [] ? count($tables).' tables, all deleted or deliberately retained' : 'Not covered: '.implode(', ', $uncovered),
            $uncovered === [] ? '' : 'Do not permanently delete accounts until these are classified in ProtectedAccountRecords.');
    }

    private function currencies(): void
    {
        $codes = array_keys(app(BusinessLocaleOptions::class)->currencies());
        $count = count($codes);
        $this->add('Active currencies', $count > 0 ? self::PASS : self::FAIL, $count > 0 ? (string) $count : 'None: a new business cannot be created',
            $count > 0 ? '' : 'Add one under Admin → Currencies.');
        $usd = DB::table('currencies')->where('code', 'USD')->where('status', true)->exists();
        $this->add('USD active', $usd ? self::PASS : self::WARNING, $usd ? 'Present' : 'Missing: SEO data and AI costs are kept in USD',
            $usd ? '' : 'Add or activate USD under Admin → Currencies.');
    }

    private function dependencies(): void
    {
        $ai = (bool) config('services.openai.active') && filled(config('services.openai.api_key'));
        $dfs = filled(config('seo.rank_tracking.dataforseo.login')) && filled(config('seo.rank_tracking.dataforseo.password'));
        $google = filled(config('services.google_business_profile.client_id')) && filled(config('services.google_business_profile.client_secret'));
        $problems = 0;
        foreach ([
            [config('ai_workspace.enabled') && ! config('grove.api_enabled'), 'AI Workspace is on without the Grove API: typed requests cannot run actions.', 'Set GROVE_API_ENABLED=true, or turn AI_WORKSPACE_ENABLED off.'],
            [config('guided_setup.auto_for_new') && ! config('guided_setup.enabled'), 'New sign-ups are sent to guided setup while it is off.', 'Set GUIDED_SETUP_ENABLED=true or GUIDED_SETUP_AUTO_FOR_NEW=false.'],
            [config('guided_setup.ai_extraction_enabled') && ! $ai, 'Guided setup AI reading is on without a working AI provider.', 'Configure OpenAI or turn GUIDED_SETUP_AI_EXTRACTION_ENABLED off.'],
            [config('agency_seo.ai_content.enabled') && ! $ai, 'Agency SEO AI drafting is on without a working AI provider.', 'Configure OpenAI or turn AGENCY_SEO_AI_CONTENT_ENABLED off.'],
            [(config('agency_seo.research.enabled') || config('agency_seo.geo_grid.enabled') || app(SeoConfig::class)->rankTrackingEnabled()) && ! $dfs, 'A paid SEO data feature is on without DataForSEO credentials.', 'Set DATAFORSEO_LOGIN and DATAFORSEO_PASSWORD.'],
            [(config('agency_seo.gbp_writes.enabled') || config('google_business_profile.publishing.enabled') || config('gbp_autopilot.autopilot.enabled')) && ! $google, 'Google writing is on without OAuth credentials.', 'Set the GOOGLE_BUSINESS_PROFILE_* variables.'],
            [config('gbp_autopilot.autopilot.enabled') && ! config('gbp_autopilot.notices.enabled'), 'Autopilot is on without change notices, so it runs nothing.', 'Set GBP_CHANGE_NOTICES_ENABLED=true or GBP_AUTOPILOT_ENABLED=false.'],
            [config('gbp_autopilot.autopilot.enabled') && ! config('google_business_profile.publishing.enabled'), 'Autopilot is on while publishing is off.', 'Set GBP_PUBLISHING_ENABLED=true or GBP_AUTOPILOT_ENABLED=false.'],
            [config('owner.ai_enabled') && ! $ai, 'Owner app AI wording is on without a working AI provider.', 'Configure OpenAI or turn OWNER_APP_AI_ENABLED off.'],
            [config('agency_seo.report_email.enabled') && in_array(config('mail.default'), ['log', 'array'], true), 'Report email is on but mail is not delivered.', 'Configure a real mailer.'],
        ] as [$broken, $detail, $fix]) {
            if ($broken) {
                $problems++;
                $this->add('Unmet dependency', self::FAIL, $detail, $fix);
            }
        }
        if ($problems === 0) {
            $this->add('Switched-on features', self::PASS, 'Each has what it depends on');
        }
    }
}
