<?php

namespace App\Library\AgencySeo;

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
        $package = $this->context->decision((int) $link->agency_workspace_id, (int) $business->id, 'rank_tracking') === Permissions::DISABLED
            ? null : $this->packages->build($link, $business, $facts);

        return $this->planner->plan($business, $facts, $this->links($link, $business), $package);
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

        $facts = $this->facts->gather($business);
        $counts = $this->sync($link, $business, $this->drafts($link, $business, $facts));
        $health = HealthScore::compute($facts);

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

    private function snapshot(int $agencyId, Business $business, array $facts, array $health): void
    {
        $since = now()->subDays(30);
        $events = DB::table('website_analytics_events')->where('occurred_at', '>=', $since)->whereIn('property_id',
            DB::table('website_analytics_properties')->where('business_id', $business->id)->select('id'));
        $organic = (clone $events)->where(function ($q) {
            foreach (OrganicTraffic::HOSTS as $host) {
                $q->orWhere('referrer_host', 'like', $host);
            }
        });
        // No website tracking at all is "unavailable", not zero.
        $tracked = $events->exists();

        AgencySeoSnapshot::query()->updateOrCreate(
            ['agency_workspace_id' => $agencyId, 'business_id' => $business->id, 'captured_on' => now('UTC')->toDateString()],
            [
                'health_score' => $health['score'], 'health_breakdown' => $health['areas'],
                'avg_map_position' => $facts['rank']['avg'], 'top3_keywords' => $facts['rank']['top3'], 'tracked_keywords' => $facts['rank']['tracked'],
                'review_requests_30d' => $facts['reviews']['requests_30d'],
                'organic_visits_30d' => $tracked ? (clone $organic)->where('kind', 'pageview')->distinct()->count('session_id') : null,
                'organic_enquiries_30d' => $tracked ? (clone $organic)->where('kind', 'form_inquiry')->count() : null,
            ],
        );
    }

    /** Where a person completes a manual step. Client pages are reached through the agency's own client screen. */
    private function links(AgencyClientWorkspaceRelationship $link, Business $business): array
    {
        $agency = $link->agencyWorkspace;
        $client = $business->workspace;
        $url = $agency && $client ? route('customer.workspaces.clients.show', [$agency->uid, $client->uid]) : null;

        return ['google' => $url, 'keywords' => $url, 'citations' => $url, 'website' => $url, 'business' => $url, 'reviews' => $url];
    }
}
