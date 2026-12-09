<?php

namespace App\Jobs\LocalSeo;

use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\Notifications;
use App\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The weekly agency alert (docs/product/AGENCY-SEO-BOARD.md): once a week, each eligible Agency's owner gets ONE
 * in-app notification summing up what needs them across all clients — map drops, a wrong main Google category,
 * clients whose review requests stopped, directory listings with wrong details, and Google drafts waiting — or nothing
 * at all when every client is on track. The detail lives on Agency → Client SEO; the alert only says where to look.
 *
 * Read-only apart from the notification itself; at most one per Agency per ISO week, however often it runs.
 */
class SendAgencySeoDigest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const NOTIFICATION_TYPE = 'agency_seo';

    /** Board action keys the alert counts, and how each is said. Order is the order of the sentence. */
    private const ALERTS = [
        'rank_drop' => ['map drop', 'map drops'],
        'gbp_category' => ['wrong main Google category', 'wrong main Google categories'],
        'no_reviews' => ['client with no review requests in 30 days', 'clients with no review requests in 30 days'],
        'fix_citations' => ['client with wrong directory details', 'clients with wrong directory details'],
        'approve_google' => ['client with Google drafts to approve', 'clients with Google drafts to approve'],
        'almost_top3' => ['search just outside the top 3', 'searches just outside the top 3'],
    ];

    private const MAX_NAMES = 3;

    public function handle(AgencySeoBoard $board, AgencyClientRelationshipManager $relationships): void
    {
        $now = Carbon::now();
        $week = $now->format('o-W');

        $agencyIds = DB::table('agency_client_workspace_relationships')
            ->where('status', AgencyClientRelationshipStatus::Active->value)
            ->distinct()->orderBy('agency_workspace_id')->pluck('agency_workspace_id');

        foreach ($agencyIds as $agencyId) {
            $agency = Workspace::query()->find($agencyId);

            if ($agency === null || $agency->owner_user_id === null || ! $relationships->agencyWorkspaceHasManagementEligibility($agency)) {
                continue;
            }

            try {
                $message = self::message($board->rows($agency, $now));
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            $key = 'agency-seo-digest:' . $agency->id . ':' . $week;

            if ($message === null || ! Cache::add($key, 1, now()->addDays(8))) {
                continue;
            }

            try {
                Notifications::create([
                    'user_id' => (int) $agency->owner_user_id,
                    'notification_for' => 'customer',
                    'notification_type' => self::NOTIFICATION_TYPE,
                    'message' => $message,
                    'mark_read' => 0,
                ]);
            } catch (Throwable $e) {
                // Release the week so a retry can still send it.
                Cache::forget($key);
                report($e);
            }
        }
    }

    /**
     * The alert sentence for an Agency's board rows, or null when nothing needs the agency. Pure.
     *
     * @param  list<array{business: \App\Models\Business, actions: list<array{key: string}>}>  $rows
     */
    public static function message(array $rows): ?string
    {
        $parts = [];

        foreach (self::ALERTS as $key => [$one, $many]) {
            $names = [];
            $count = 0;

            foreach ($rows as $row) {
                $n = count(array_filter($row['actions'], fn (array $a): bool => $a['key'] === $key));

                if ($n > 0) {
                    // Per-search alerts count searches; per-client alerts count clients.
                    $count += in_array($key, ['rank_drop', 'almost_top3'], true) ? $n : 1;
                    $names[] = mb_substr((string) $row['business']->name, 0, 40);
                }
            }

            if ($count === 0) {
                continue;
            }

            $shown = array_slice($names, 0, self::MAX_NAMES);
            $more = count($names) - count($shown);
            $parts[] = $count . ' ' . ($count === 1 ? $one : $many) . ' (' . implode(', ', $shown) . ($more > 0 ? ' and ' . $more . ' more' : '') . ')';
        }

        return $parts === [] ? null : 'Client SEO this week: ' . implode('; ', $parts) . '. Open Agency → Client SEO to work through it.';
    }
}
