<?php

namespace App\Library\LocalSeo;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Enums\Seo\SeoAuditRunStatus;
use App\Enums\Business\BusinessIndustry;
use App\Enums\Business\BusinessStatus;
use App\Enums\Website\WebsiteStatus;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\BusinessEventFollowUp;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use App\Library\Workspace\AgencyClientRelationshipManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The agency's SEO board (docs/product/AGENCY-SEO-BOARD.md): one row per managed client Business, and the "SEO this
 * week" list — the few actions that move each client toward the local top 3, most important first.
 *
 * Read-only. The client set is exactly the Agency's ACTIVE client relationships; every query is bounded to those
 * Businesses' ids and batched, so the board costs the same number of queries for 1 client as for 100.
 */
final class AgencySeoBoard
{
    /** A local position this many places worse than the previous check is a drop worth acting on. */
    public const RANK_DROP_PLACES = 3;

    /** Rank checks older than this are not shown as current. */
    public const RANK_WINDOW_DAYS = 45;

    /** Map positions just outside the 3-pack: the cheapest wins, so they get their own action. */
    public const ALMOST_FROM = 4;

    public const ALMOST_TO = 10;

    /** At most this many "almost top 3" keywords per client, best first, so the list stays a to-do list. */
    public const MAX_ALMOST = 3;

    public const MAX_BUSINESSES = 300;

    public function __construct(private readonly AgencyClientRelationshipManager $relationships)
    {
    }

    /**
     * @return list<Business> the agency's managed client Businesses, by name
     */
    public function businesses(Workspace $agency): array
    {
        return $this->clientBusinesses($agency)->orderBy('name')->orderBy('id')->limit(self::MAX_BUSINESSES)->get()->all();
    }

    /** One managed Business by uid, or null when it is not a current client of this agency (never capped). */
    public function business(Workspace $agency, string $businessUid): ?Business
    {
        return $this->clientBusinesses($agency)->where('uid', $businessUid)->first();
    }

    /** Businesses of the Agency's ACTIVE client Workspaces. Inactive ones are left out; drafts (client still setting up) stay. */
    private function clientBusinesses(Workspace $agency): \Illuminate\Database\Eloquent\Builder
    {
        $clientWorkspaceIds = $this->relationships->findActiveForAgencyWorkspace((int) $agency->id)
            ->pluck('client_workspace_id')->map(fn ($id): int => (int) $id)->all();

        return Business::query()->whereIn('workspace_id', $clientWorkspaceIds === [] ? [0] : $clientWorkspaceIds)
            ->where('status', '!=', BusinessStatus::Inactive->value);
    }

    /**
     * @return list<array{business: Business, workspace_uid: string, facts: array<string, mixed>, actions: list<array{key: string, weight: int, text: string}>}>
     */
    public function rows(Workspace $agency, ?Carbon $now = null): array
    {
        $now ??= now();
        $businesses = $this->businesses($agency);

        if ($businesses === []) {
            return [];
        }

        $ids = array_map(fn (Business $business): int => (int) $business->id, $businesses);
        $workspaceUids = Workspace::query()->whereIn('id', array_unique(array_map(fn (Business $b): int => (int) $b->workspace_id, $businesses)))->pluck('uid', 'id');
        $photoBooth = array_values(array_map(fn (Business $b): int => (int) $b->id, array_filter($businesses,
            fn (Business $b): bool => $b->industry === BusinessIndustry::PhotoBoothService)));
        $facts = $this->facts($ids, $photoBooth, $now);
        $snapshots = \Illuminate\Support\Facades\Cache::many(array_map(
            fn (Business $b) => AgencySeoRoutine::key($agency->id, $b), $businesses));
        $rows = [];

        foreach ($businesses as $business) {
            $f = $facts[(int) $business->id];
            $snapshot = $snapshots[AgencySeoRoutine::key($agency->id, $business)] ?? null;
            $f['built_site'] = ! empty($snapshot['sites']);
            $rows[] = [
                'routine' => $snapshot,
                'business' => $business,
                'workspace_uid' => (string) ($workspaceUids[$business->workspace_id] ?? ''),
                'facts' => $f,
                'actions' => self::actions($f),
            ];
        }

        // Clients that need the most attention first.
        usort($rows, fn (array $a, array $b): int => [array_sum(array_column($b['actions'], 'weight')), $a['business']->name]
            <=> [array_sum(array_column($a['actions'], 'weight')), $b['business']->name]);

        return $rows;
    }

    /**
     * The "SEO this week" actions for one client, from its facts. Pure: the board's rules live here and nowhere else.
     *
     * @param  array<string, mixed>  $f
     * @return list<array{key: string, weight: int, text: string}>
     */
    public static function actions(array $f): array
    {
        $actions = [];
        $add = function (string $key, int $weight, string $text) use (&$actions): void {
            $actions[] = ['key' => $key, 'weight' => $weight, 'text' => $text];
        };

        if (! $f['gbp_connected']) {
            $add('connect_google', 100, 'Connect their Google Business Profile');
        } elseif (! $f['gbp_verified']) {
            $add('verify_google', 90, 'Their Google location is not verified: finish verification on Google');
        }

        if (($f['gbp_category'] ?? null) !== null) {
            $add('gbp_category', 85, 'Check whether "' . $f['gbp_category'] . '" describes their main business. Keep it if accurate. Use secondary categories only for real additional services.');
        }

        foreach ($f['rank_drops'] as $drop) {
            $add('rank_drop', 80, '"' . $drop['phrase'] . '" fell from #' . $drop['from'] . ' to #' . $drop['to'] . ' on the map');
        }

        foreach ($f['almost_top3'] ?? [] as $near) {
            $add('almost_top3', 65, '"' . $near['phrase'] . '" is #' . $near['position'] . ' on the map: check that a relevant service page covers this area with real local examples and internal links');
        }

        if ($f['gbp_drafts'] > 0) {
            $add('approve_google', 70, 'Approve ' . $f['gbp_drafts'] . ' Google ' . ($f['gbp_drafts'] === 1 ? 'post or reply' : 'posts and replies'));
        }

        if ($f['events_pending'] > 0) {
            $add('event_photos', 60, 'Add venue and photos for ' . $f['events_pending'] . ' finished ' . ($f['events_pending'] === 1 ? 'event' : 'events'));
        }

        if (! $f['review_link']) {
            $add('review_link', 55, 'Save their Google review link');
        } elseif (! $f['auto_reviews']) {
            $add('auto_reviews', 50, 'Turn on automatic review requests after every event');
        }

        if (! $f['website_published'] && empty($f['built_site'])) {
            $add('publish_website', 45, 'Confirm their website address or publish a site');
        } elseif ($f['audit_critical'] > 0) {
            $add('fix_audit', 40, 'Fix ' . $f['audit_critical'] . ' critical website ' . ($f['audit_critical'] === 1 ? 'issue' : 'issues'));
        }

        if ($f['citations_wrong'] > 0) {
            $add('fix_citations', 35, 'Correct ' . $f['citations_wrong'] . ' directory ' . ($f['citations_wrong'] === 1 ? 'listing' : 'listings') . ' with wrong details');
        }

        if ($f['tracked_keywords'] === 0) {
            $add('track_keywords', 30, 'Review tracking for a real service in a city they serve');
        }

        if ($f['website_published'] && $f['reviews_30d'] === 0 && $f['review_link'] && $f['auto_reviews']) {
            $add('no_reviews', 20, 'No review requests went out in 30 days: check that finished events are being marked');
        }

        usort($actions, fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);

        return $actions;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function facts(array $ids, array $photoBoothIds, Carbon $now): array
    {
        $count = fn (string $table, callable $scope): array => $scope(DB::table($table)->whereIn('business_id', $ids))
            ->groupBy('business_id')->pluck(DB::raw('count(*)'), 'business_id')->map(fn ($n): int => (int) $n)->all();

        $connected = DB::table('business_google_connections')->whereIn('business_id', $ids)
            ->where('product', GoogleConnectionProduct::BusinessProfile->value)->where('state', GoogleConnectionState::Active->value)
            ->pluck('business_id')->map(fn ($id): int => (int) $id)->flip()->all();
        $verified = DB::table('business_google_locations')->whereIn('business_id', $ids)->where('has_voice_of_merchant', true)
            ->pluck('business_id')->map(fn ($id): int => (int) $id)->flip()->all();
        $drafts = $count('gbp_publish_items', fn ($q) => $q->where('status', GbpPublishItem::STATUS_DRAFT));
        $events = $count('business_event_followups', fn ($q) => $q->where('status', BusinessEventFollowUp::STATUS_PENDING));
        $reviewLinks = DB::table('seo_location_review_links as l')->join('business_locations as bl', 'bl.id', '=', 'l.business_location_id')
            ->whereIn('bl.business_id', $ids)->pluck('bl.business_id')->map(fn ($id): int => (int) $id)->flip()->all();
        $autoReviews = DB::table('business_local_seo_settings')->whereIn('business_id', $ids)->where('auto_review_requests', true)
            ->pluck('business_id')->map(fn ($id): int => (int) $id)->flip()->all();
        $reviews = $count('seo_review_requests', fn ($q) => $q->where('created_at', '>=', $now->copy()->subDays(30)));
        $published = DB::table('websites')->whereIn('business_id', $ids)->where('status', WebsiteStatus::Published->value)
            ->pluck('business_id')->map(fn ($id): int => (int) $id)->flip()->all();
        $citationsWrong = $count('seo_citations', fn ($q) => $q->where('status', 'needs_correction'));
        $tracked = $count('seo_rank_targets', fn ($q) => $q->where('tracking_state', 'tracking'));
        $audit = $this->latestAuditCritical($ids);
        [$drops, $almost] = $this->rankSignals($ids, $now);
        $categories = $this->wrongCategories($photoBoothIds, $now);

        $facts = [];
        foreach ($ids as $id) {
            $facts[$id] = [
                'gbp_connected' => isset($connected[$id]),
                'gbp_verified' => isset($verified[$id]),
                'gbp_drafts' => $drafts[$id] ?? 0,
                'events_pending' => $events[$id] ?? 0,
                'review_link' => isset($reviewLinks[$id]),
                'auto_reviews' => isset($autoReviews[$id]),
                'reviews_30d' => $reviews[$id] ?? 0,
                'website_published' => isset($published[$id]),
                'audit_critical' => $audit[$id] ?? 0,
                'citations_wrong' => $citationsWrong[$id] ?? 0,
                'tracked_keywords' => $tracked[$id] ?? 0,
                'rank_drops' => $drops[$id] ?? [],
                'almost_top3' => $almost[$id] ?? [],
                'gbp_category' => $categories[$id] ?? null,
                'best_local_position' => null,
            ];
        }

        foreach ($this->bestLocalPositions($ids, $now) as $id => $position) {
            $facts[$id]['best_local_position'] = $position;
        }

        return $facts;
    }

    /**
     * Critical findings of each Business's newest completed audit.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function latestAuditCritical(array $ids): array
    {
        $latest = DB::table('seo_audit_runs')->whereIn('business_id', $ids)->where('status', SeoAuditRunStatus::Completed->value)
            ->groupBy('business_id')->pluck(DB::raw('max(id)'), 'business_id');

        return $latest->isEmpty() ? [] : DB::table('seo_audit_runs')->whereIn('id', $latest->values())
            ->pluck('critical_count', 'business_id')->map(fn ($n): int => (int) $n)->all();
    }

    /**
     * Per tracked map (local) keyword, from its newest two checks in the last 45 days:
     *  - a DROP is the newest being RANK_DROP_PLACES or more places worse, or the keyword leaving the map results it was in;
     *  - ALMOST TOP 3 is the newest check finding it at ALMOST_FROM..ALMOST_TO (and not a drop: that is reported once).
     *
     * @param  list<int>  $ids
     * @return array{0: array<int, list<array{phrase: string, from: int, to: int|string}>>, 1: array<int, list<array{phrase: string, position: int}>>}
     */
    private function rankSignals(array $ids, Carbon $now): array
    {
        // Only the newest two checks per target are read (no row cap that could starve later clients).
        $ranked = DB::table('seo_rank_observations as o')
            ->join('seo_rank_targets as t', 't.id', '=', 'o.seo_rank_target_id')
            ->join('seo_keywords as k', 'k.id', '=', 't.seo_keyword_id')
            ->whereIn('o.business_id', $ids)->where('o.check_type', 'local')->where('t.tracking_state', 'tracking')
            ->where('o.checked_at', '>=', $now->copy()->subDays(self::RANK_WINDOW_DAYS))
            ->select(['o.business_id', 'o.seo_rank_target_id', 'o.status', 'o.position', 'k.phrase'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY o.seo_rank_target_id ORDER BY o.checked_at DESC, o.id DESC) AS rn');
        $observations = DB::query()->fromSub($ranked, 'r')->where('rn', '<=', 2)
            ->orderBy('seo_rank_target_id')->orderBy('rn')->get();

        $drops = [];
        $almost = [];
        foreach ($observations->groupBy('seo_rank_target_id') as $series) {
            [$newest, $previous] = [$series->get(0), $series->get(1)];
            $phrase = mb_substr((string) $newest->phrase, 0, 80);
            $found = $newest->status === 'found' && $newest->position !== null;

            if ($previous !== null && $previous->status === 'found' && $previous->position !== null
                && (! $found || (int) $newest->position - (int) $previous->position >= self::RANK_DROP_PLACES)) {
                $drops[(int) $newest->business_id][] = ['phrase' => $phrase, 'from' => (int) $previous->position, 'to' => $found ? (int) $newest->position : 'not shown'];

                continue;
            }

            if ($found && (int) $newest->position >= self::ALMOST_FROM && (int) $newest->position <= self::ALMOST_TO) {
                $almost[(int) $newest->business_id][] = ['phrase' => $phrase, 'position' => (int) $newest->position];
            }
        }

        foreach ($almost as $id => $list) {
            usort($list, fn (array $a, array $b): int => [$a['position'], $a['phrase']] <=> [$b['position'], $b['phrase']]);
            $almost[$id] = array_slice($list, 0, self::MAX_ALMOST);
        }

        return [$drops, $almost];
    }

    /**
     * Photo-booth clients whose Google profile (fresh read-only mirror only: an expired mirror is never shown as current)
     * has a main category that is not a photo-booth one. The main category is the single strongest map-pack relevance
     * signal Google has. Returns the current category name, by Business id.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function wrongCategories(array $ids, Carbon $now): array
    {
        if ($ids === []) {
            return [];
        }

        $wrong = [];
        $bindings = BusinessGoogleLocation::query()->whereIn('business_id', $ids)->where('mirror_expires_at', '>', $now)
            ->orderBy('id')->get(['id', 'business_id', 'profile_mirror', 'mirror_fetched_at', 'mirror_expires_at']);

        foreach ($bindings as $binding) {
            if (! $binding->mirrorIsFresh($now)) {
                continue;
            }

            $category = trim((string) (((array) $binding->profile_mirror)['primary_category_name'] ?? ''));

            if ($category !== '' && ! self::isPhotoBoothCategory($category)) {
                $wrong[(int) $binding->business_id] ??= mb_substr($category, 0, 80);
            }
        }

        return $wrong;
    }

    public static function isPhotoBoothCategory(string $category): bool
    {
        return (bool) preg_match('/photo\s*booth/i', $category);
    }

    /**
     * Best newest map position across each Business's CURRENTLY tracked keywords, checked within the rank window (the
     * headline number on the board). A keyword no longer tracked, or a check gone stale, never shows as current.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function bestLocalPositions(array $ids, Carbon $now): array
    {
        $newest = DB::table('seo_rank_observations as o')->join('seo_rank_targets as t', 't.id', '=', 'o.seo_rank_target_id')
            ->whereIn('o.business_id', $ids)->where('o.check_type', 'local')->where('t.tracking_state', 'tracking')
            ->where('o.checked_at', '>=', $now->copy()->subDays(self::RANK_WINDOW_DAYS))
            ->groupBy('o.seo_rank_target_id')->selectRaw('max(o.id) as newest_id')->pluck('newest_id');

        return $newest->isEmpty() ? [] : DB::table('seo_rank_observations')->whereIn('id', $newest)->where('status', 'found')
            ->whereNotNull('position')->groupBy('business_id')->pluck(DB::raw('min(position)'), 'business_id')
            ->map(fn ($n): int => (int) $n)->all();
    }
}
