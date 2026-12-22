<?php

namespace App\Library\LocalSeo;

use App\Enums\Business\BusinessStatus;
use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Library\Seo\Rank\SeoRankPlan;
use App\Library\Seo\Rank\SeoRankTargetManager;
use App\Library\Seo\Rank\SeoRankTrackingBudget;
use App\Library\Seo\SeoKeywordManager;
use App\Library\ViewAs\ViewAsManager;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\SeoRankTarget;
use App\Models\Workspace;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Only issued inside approve(), for one exact agency-funded business-wide search. */
final class AgencyRankApproval
{
    private function __construct(
        public readonly int $actor,
        public readonly Business $business,
        public readonly array $terms,
    ) {
    }

    public static function permitted(Workspace $agency): bool
    {
        return Auth::check() && (int) Auth::id() === (int) $agency->owner_user_id
            && app(ViewAsManager::class)->current(Auth::user()) === null;
    }

    public static function approve(Workspace $agency, string $uid, string $hash): bool
    {
        return DB::transaction(function () use ($agency, $uid, $hash) {
            $agency = Workspace::lockForUpdate()->find($agency->id);
            $access = app(AgencyClientRelationshipManager::class);
            if (! $agency || ! self::permitted($agency) || ! $access->actorHasAgencyAuthority(Auth::id(), $agency)
                || ! $access->agencyWorkspaceHasManagementEligibility($agency)) {
                return false;
            }

            $business = app(AgencySeoBoard::class)->business($agency, $uid);
            if (! $business) {
                return false;
            }
            $business = Business::where('status', BusinessStatus::Active->value)->lockForUpdate()->find($business->id);
            if (! $business) {
                return false;
            }
            $link = self::link($business, $agency->id)->lockForUpdate()->first();
            $key = AgencySeoRoutine::key($agency->id, $business);
            $prepared = Cache::get($key)['proposal'] ?? null;
            if (! $link || ! $prepared || ! hash_equals($prepared['hash'], $hash)) {
                return false;
            }
            $notes = [];
            $terms = app(AgencySeoRoutine::class)->proposal($link, $business, $notes);
            if (! $terms || ! hash_equals($terms['hash'], $hash)) {
                return false;
            }

            $approval = new self(Auth::id(), $business, $terms);
            $keyword = app(SeoKeywordManager::class)->agencyKeyword($approval);
            app(SeoRankTargetManager::class)->startAgencyTracking($approval, $keyword);
            DB::afterCommit(fn () => Cache::forget($key));

            return true;
        });
    }

    private static function link(Business $business, int $agencyId)
    {
        return AgencyClientWorkspaceRelationship::where('agency_workspace_id', $agencyId)
            ->where('client_workspace_id', $business->workspace_id)
            ->where('status', AgencyClientRelationshipStatus::Active->value);
    }

    public static function covers(SeoRankTarget $target, Business $business, SeoRankPlan $plan, SeoRankTrackingBudget $budget): bool
    {
        if ($target->getRawOriginal('agency_approval') === null) {
            return true;
        }
        $terms = $target->agency_approval;
        if (! is_array($terms) || $plan->isTrial || $plan->budgetWorkspaceId !== (int) ($terms['agency'] ?? 0)
            || $plan->monthlyCapMicros > ($terms['cap'] ?? 0) || $plan->cadenceDays < ($terms['days'] ?? PHP_INT_MAX)
            || AgencySeoRoutine::cost($budget) > ($terms['cost'] ?? 0) || $budget->providerKey() !== ($terms['provider'] ?? null)
            || (int) $business->id !== (int) ($terms['business'] ?? 0)
            || $target->keyword?->phrase !== ($terms['phrase'] ?? null)
            || (int) $target->search_location_code !== (int) ($terms['code'] ?? 0)) {
            return false;
        }
        $link = self::link($business, $plan->budgetWorkspaceId)->whereKey($terms['link'] ?? 0)->first();
        $agency = $link?->agencyWorkspace;

        return $agency && (int) $agency->owner_user_id === (int) $target->created_by_user_id
            && app(AgencyClientRelationshipManager::class)->agencyWorkspaceHasManagementEligibility($agency);
    }
}
