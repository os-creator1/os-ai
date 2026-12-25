<?php

namespace App\Library\AgencySeo;

use App\Library\GbpAutopilot\AutopilotRunner;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\SelfManaged;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoSnapshot;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * One client's refresh: gather what MotionGrove knows, plan, reconcile the task list, and keep the small cached picture
 * (facts, health, today's snapshot) the agency screens read so they never re-audit on page load.
 */
final class ClientRefresher
{
    public function __construct(
        private readonly ClientFacts $facts,
        private readonly Planner $planner,
        private readonly TaskStore $store,
        private readonly AgencySeoContext $context,
        private readonly RankPackage $packages,
    ) {}

    /** @return list<array<string, mixed>> */
    public function drafts(AgencyClientWorkspaceRelationship $link, Business $business, ?array $facts = null): array
    {
        $facts ??= $this->facts->gather($business);
        // Drafts belong to the agency that made them.
        $facts['contents'] = array_values(array_filter($facts['contents'] ?? [], fn ($c) => (int) $c['agency_workspace_id'] === (int) $link->agency_workspace_id));
        $self = SelfManaged::is($link);
        if ($this->context->decision((int) $link->agency_workspace_id, (int) $business->id, 'reply_preparation') === Permissions::DISABLED) {
            $facts['gbp_drafts'] = array_values(array_filter($facts['gbp_drafts'] ?? [], fn ($d) => $d['kind'] !== 'review_reply'));
        }
        $package = $self || $this->context->decision((int) $link->agency_workspace_id, (int) $business->id, 'rank_tracking') === Permissions::DISABLED
            ? null : $this->packages->build($link, $business, $facts);

        $drafts = $this->planner->plan($business, $facts, $this->links($link, $business), $package);
        // A self-managed business gets the Google work only; the rest is the agency service.
        if ($self) {
            $drafts = array_values(array_filter($drafts, fn (array $d): bool => in_array($d['action'], ['gbp_item', 'gbp_profile'], true)
                || ($d['action'] === 'content' && ($d['payload']['type'] ?? null) === 'gbp_post') || str_starts_with($d['rule'], 'GBP-')));
        }

        return GbpSettings::mode((int) $link->agency_workspace_id, (int) $business->id) === GbpSettings::MANUAL ? self::recommendationsOnly($drafts) : $drafts;
    }

    /** Manual mode: the same findings, as things for a person to do on Google. Nothing is prepared for sending. */
    private static function recommendationsOnly(array $drafts): array
    {
        foreach ($drafts as &$draft) {
            if (in_array($draft['action'], ['gbp_item', 'gbp_profile'], true) || ($draft['action'] === 'content' && ($draft['payload']['type'] ?? null) === 'gbp_post')) {
                $draft = ['action' => 'manual', 'blocked' => true, 'payload' => [],
                    'evidence' => array_merge($draft['evidence'], ['Manual mode: MotionGrove recommends this but does not send it.'])] + $draft;
            }
        }

        return $drafts;
    }

    public function sync(AgencyClientWorkspaceRelationship $link, Business $business, array $drafts): array
    {
        return $this->store->sync($link, $business, $drafts);
    }

    /** @return array{created: int, updated: int, closed: int}|null null when the agency may not work on this client now */
    public function refresh(Workspace $agency, Business $business): ?array
    {
        $agencyId = (int) $agency->id;
        $link = $this->context->relationship($agencyId, $business);
        if ($link === null || ! $this->context->eligible($agency) || $this->context->paused($agencyId, (int) $business->id)) {
            return null;
        }

        // The read-only work first, so the plan below sees it: the Google profile audit and the 30-day drafts.
        $this->prepare($agency, $business, $link);
        $facts = $this->facts->gather($business);
        $counts = $this->sync($link, $business, $this->drafts($link, $business, $facts));
        app(AutopilotRunner::class)->run($agency, $business);
        app(\App\Library\GbpAutopilot\Blockers::class)->alert($agency, $business);
        if (SelfManaged::is($link)) {
            $this->context->clientSettings($agencyId, (int) $business->id)->fill(['last_audited_at' => now(), 'last_error' => null])->save();

            return $counts;
        }
        $health = HealthScore::compute($facts);

        // Preset work: give a newly linked client the approved preset, then retry anything it could not set up before.
        $presets = app(Presets::class);
        $presets->assignNew($agency, $business, $link);
        $client = $this->context->clientSettings($agencyId, (int) $business->id);
        if ($client->preset !== null && $client->preset_pending !== null) {
            $presets->apply($agency, $business);
        }

        $client = $this->context->clientSettings($agencyId, (int) $business->id);
        $first = $client->onboarded_at === null;
        $client->fill([
            'onboarded_at' => $client->onboarded_at ?? now(), 'last_audited_at' => now(), 'last_error' => null,
            'facts' => $facts + ['health' => $health],
        ])->save();
        if ($first) {
            ActivityLog::record($agencyId, (int) $business->id, 'onboarded', $business->name.' was added and audited. '.$counts['created'].' items prepared.');
        }

        $this->snapshot($agencyId, $business, $facts, $health);

        return $counts;
    }

    private function prepare(Workspace $agency, Business $business, AgencyClientWorkspaceRelationship $link): void
    {
        $on = fn (string $key): bool => $this->context->decision((int) $agency->id, (int) $business->id, $key) === Permissions::AUTOMATIC;
        $self = SelfManaged::is($link);
        $steps = [
            'gbp_audit' => function () use ($business) {
                $audit = app(Gbp\ProfileAudit::class);
                $age = DB::table('agency_seo_gbp_audits')->where('business_id', $business->id)->value('fetched_at');
                if ($age === null || \Illuminate\Support\Carbon::parse($age)->lt(now()->subDays(7)) || Gbp\ProfileAudit::outdated((int) $business->id)) {
                    $audit->run($business);
                }
            },
            'content_preparation' => fn () => app(Content\ContentCalendar::class)->prepare($agency, $business, (int) $link->id),
            'website_audit' => fn () => app(Google\GoogleSeoSync::class)->sync($business),
            'keyword_research' => function () use ($agency, $business) {
                $research = app(Research\KeywordResearchRunner::class);
                if ($research->available() && app(SpendGate::class)->active((int) $agency->id, (int) $business->id, SpendGate::KEYWORD_RESEARCH) !== null) {
                    $research->run($agency, $business);
                }
            },
        ];
        foreach ($steps as $permission => $step) {
            if (! $on($permission) || ($self && ! in_array($permission, ['gbp_audit', 'content_preparation'], true))) {
                continue;
            }
            try {
                $step();
            } catch (ExecutionRefused $e) {
                \Illuminate\Support\Facades\Log::info('Agency SEO step not run.', ['business_id' => $business->id, 'step' => $permission, 'reason' => $e->getMessage()]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Agency SEO preparation step failed.', ['business_id' => $business->id, 'step' => $permission, 'exception' => $e::class]);
            }
        }
    }

    private function snapshot(int $agencyId, Business $business, array $facts, array $health): void
    {
        $since = now()->subDays(30);
        $properties = DB::table('website_analytics_properties')->where('business_id', $business->id)->pluck('id')->all();
        // No website tracking at all is "unavailable", not zero.
        $tracked = DB::table('website_analytics_events')->whereIn('property_id', $properties)->where('occurred_at', '>=', $since)->exists();
        $organic = $tracked ? OrganicTraffic::counts($properties, $since) : null;

        AgencySeoSnapshot::query()->updateOrCreate(
            ['agency_workspace_id' => $agencyId, 'business_id' => $business->id, 'captured_on' => now('UTC')->toDateString()],
            [
                'health_score' => $health['score'], 'health_breakdown' => $health['areas'],
                'avg_map_position' => $facts['rank']['avg'], 'top3_keywords' => $facts['rank']['top3'], 'tracked_keywords' => $facts['rank']['tracked'],
                'review_requests_30d' => $facts['reviews']['requests_30d'],
                'organic_visits_30d' => $organic['visits'] ?? null,
                'organic_enquiries_30d' => $organic['enquiries'] ?? null,
            ],
        );
    }

    /** Where a person completes a manual step. Client pages are reached through the agency's own client screen. */
    private function links(AgencyClientWorkspaceRelationship $link, Business $business): array
    {
        $agency = $link->agencyWorkspace;
        $client = $business->workspace;
        $url = $agency && $client ? (SelfManaged::is($link)
            ? route('customer.workspaces.businesses.gbp-automation.show', [$client->uid, $business->uid])
            : route('customer.workspaces.clients.show', [$agency->uid, $client->uid])) : null;

        return ['google' => $url, 'keywords' => $url, 'citations' => $url, 'website' => $url, 'business' => $url, 'reviews' => $url];
    }
}
