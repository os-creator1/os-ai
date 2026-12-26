<?php

namespace App\Console\Commands;

use App\Library\Ai\Providers\OpenAiCompletionClient;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Presets;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Seo\SeoConfig;
use App\Models\AgencySeoClientSetting;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only production readiness report for Agency SEO: what is switched on, which credentials are present (never
 * their values), whether the queue and scheduler are moving, and what each linked client still needs. It writes
 * nothing and calls no provider.
 */
class AgencySeoDoctor extends Command
{
    protected $signature = 'agency-seo:doctor {--agency= : only this agency workspace id}';

    protected $description = 'Read-only check of Agency SEO configuration, workers and client readiness';

    public function handle(AgencySeoContext $context, AgencySeoBoard $board, ClientFacts $facts, Presets $presets): int
    {
        $this->configuration();
        $this->workers();

        $ids = $this->option('agency') !== null ? [(int) $this->option('agency')]
            : DB::table('agency_client_workspace_relationships')->where('status', 'active')->distinct()->orderBy('agency_workspace_id')
                ->pluck('agency_workspace_id')->all();
        if ($ids === []) {
            $this->warn('No agency has a linked client.');
        }
        foreach ($ids as $id) {
            if (($agency = Workspace::query()->find($id)) !== null) {
                $this->agency($agency, $context, $board, $facts, $presets);
            }
        }

        $this->call('gbp:doctor');

        return self::SUCCESS;
    }

    private function configuration(): void
    {
        $on = fn (mixed $v): string => $v ? 'on' : 'OFF';
        $set = fn (mixed $v): string => trim((string) $v) !== '' ? 'set' : 'MISSING';
        $seo = app(SeoConfig::class);

        $this->info('Configuration (values are never printed)');
        $this->table(['Setting', 'Environment variable', 'State'], [
            ['Rank tracking', 'SEO_RANK_TRACKING_ENABLED', $on($seo->rankTrackingEnabled())],
            ['DataForSEO login', 'DATAFORSEO_LOGIN', $set(config('seo.rank_tracking.dataforseo.login'))],
            ['DataForSEO password', 'DATAFORSEO_PASSWORD', $set(config('seo.rank_tracking.dataforseo.password'))],
            ['Map grid scans', 'AGENCY_SEO_GEO_GRID_ENABLED', $on(config('agency_seo.geo_grid.enabled'))],
            ['Keyword and competitor research', 'AGENCY_SEO_RESEARCH_ENABLED', $on(config('agency_seo.research.enabled'))],
            ['AI drafting', 'AGENCY_SEO_AI_CONTENT_ENABLED', $on(config('agency_seo.ai_content.enabled'))],
            ['Report email', 'AGENCY_SEO_REPORT_EMAIL_ENABLED', $on(config('agency_seo.report_email.enabled'))],
            ['Google profile writes', 'AGENCY_SEO_GBP_WRITES_ENABLED', $on(config('agency_seo.gbp_writes.enabled'))],
            ['Google posts and review replies', 'GBP_PUBLISHING_ENABLED', $on(GbpPublisher::enabled())],
            ['Google OAuth client id', 'GOOGLE_BUSINESS_PROFILE_CLIENT_ID', $set(config('services.google_business_profile.client_id'))],
            ['Google OAuth client secret', 'GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET', $set(config('services.google_business_profile.client_secret'))],
            ['Business Profile redirect', 'GOOGLE_BUSINESS_PROFILE_REDIRECT', $set(config('services.google_business_profile.redirect'))],
            ['OpenAI', 'OPENAI_ACTIVE', $on(config('services.openai.active'))],
            ['OpenAI key', 'OPENAI_API_KEY', $set(config('services.openai.api_key'))],
        ]);
        $this->line('Business Profile redirect URL to register: '.url('/gbp/oauth/callback'));
        $this->line('Search Console / Analytics redirect URL to register: '.(config('agency_seo.google.redirect') ?: url('/agency/seo/google/callback')));

        $routes = [];
        $retiring = null;
        foreach ((array) config('ai.routes') as $name => $route) {
            $ends = OpenAiCompletionClient::retiresOn($route['model']);
            $retiring ??= $ends;
            $routes[] = [$name, $route['model'], array_key_first(OpenAiCompletionClient::outputLimit($route['model'], 1)), $ends === null ? 'ok' : 'retires '.$ends];
        }
        $this->table(['AI route', 'Model', 'Output parameter', 'Status'], $routes);
        if ($retiring !== null) {
            $this->error('AI routes use models OpenAI shuts down on '.$retiring.'. Set the AI_ROUTE_*_MODEL and price variables before then.');
        }
    }

    private function workers(): void
    {
        $oldest = DB::table('jobs')->whereIn('queue', ['automation', 'default', 'batch'])->min('created_at');
        $minutes = $oldest === null ? 0 : (int) floor((time() - (int) $oldest) / 60);
        $audited = AgencySeoClientSetting::query()->max('last_audited_at');

        $this->info('Workers');
        $this->table(['Check', 'State'], [
            ['Waiting jobs', (string) DB::table('jobs')->count()],
            ['Oldest waiting job', $oldest === null ? 'none' : $minutes.' minutes'.($minutes > 15 ? ' (worker or scheduler is NOT keeping up)' : '')],
            ['Failed jobs', (string) DB::table('failed_jobs')->count()],
            ['Last Agency SEO client audit', $audited === null ? 'never (scheduler has not run the plan step, or no clients)' : (string) $audited],
        ]);
    }

    private function agency(Workspace $agency, AgencySeoContext $context, AgencySeoBoard $board, ClientFacts $facts, Presets $presets): void
    {
        $id = (int) $agency->id;
        $settings = $context->settings($id);
        $this->info('Agency #'.$id.' '.$agency->name);
        $this->line('Eligible: '.($context->eligible($agency) ? 'yes' : 'NO').'; automation: '
            .($settings->paused_at !== null || ! $settings->automation_enabled ? 'PAUSED' : 'on')
            .'; new clients audited automatically: '.($settings->auto_onboard ? 'yes' : 'NO'));

        $rows = [];
        $count = 0;
        foreach ($board->businesses($agency) as $business) {
            $f = $facts->gather($business);
            $client = $context->clientSettings($id, (int) $business->id);
            $located = collect($f['locations'])->contains(fn ($l) => $l['lat'] !== null && $l['lng'] !== null);
            $properties = DB::table('seo_google_properties')->where('business_id', $business->id)->pluck('product')->all();
            $needs = array_keys(array_filter([
                'website' => $f['website']['type'] === 'none',
                'services' => $f['services'] === [],
                'city' => ($f['locations'][0]['city'] ?? null) === null,
                'map position' => ! $located,
                'Google Business Profile sign-in' => ! $f['google']['connected'],
                'Google verification' => $f['google']['connected'] && ! $f['google']['verified'],
                'Search Console' => ! in_array('search_console', $properties, true),
                'Analytics' => ! in_array('analytics', $properties, true),
            ]));
            $rows[] = [$business->name, $f['website']['type'], ClientFacts::siteUrl($business, $f['website']['sites']) ?? '-',
                count($f['services']), count($f['locations']), $client->preset ?? '-', $needs === [] ? 'nothing' : implode(', ', $needs)];
            $count++;
        }
        $this->table(['Client', 'Website', 'Address', 'Services', 'Locations', 'Preset', 'Still needed'], $rows);

        $money = fn (int $micros): string => '$'.number_format($micros / 1_000_000, 2);
        $costs = [];
        foreach (array_keys(Presets::all()) as $preset) {
            $costs[] = [$preset, $money($presets->estimate($preset, false)['total'] * $count), $money($presets->estimate($preset, true)['total'] * $count)];
        }
        $this->table(["Monthly estimate for {$count} clients", 'Without AI', 'With AI (maximum)'], $costs);
        $this->line('Current monthly limit: '.$money($presets->limit($id)).'; committed by presets: '.$money($presets->committed($id)));
    }
}
