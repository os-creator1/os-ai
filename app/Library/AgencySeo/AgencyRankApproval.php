<?php

namespace App\Library\AgencySeo;

use App\Library\Seo\Rank\SeoRankPlan;
use App\Library\Seo\Rank\SeoRankTargetManager;
use App\Library\Seo\Rank\SeoRankTrackingBudget;
use App\Library\Seo\SeoKeywordManager;
use App\Library\Seo\SeoPhraseNormalizer;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\SeoKeyword;
use App\Models\SeoRankTarget;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The agency owner's consent for one exact agency-funded search (adapted from draft PR #884). It can only be created by
 * activate(), and the terms are stored on the rank target: every later paid check re-verifies them (covers()), so an
 * unlink, a pause, a price rise, a faster cadence or a lower cap stops spending without anyone remembering to.
 */
final class AgencyRankApproval
{
    private function __construct(
        public readonly int $actor,
        public readonly Business $business,
        public readonly array $terms,
    ) {}

    /**
     * Track every search of an approved package, all or nothing.
     *
     * @param  array<string, mixed>  $package  RankPackage terms the owner approved
     * @return list<int> target ids
     */
    public static function activate(User $owner, Business $business, array $package): array
    {
        return DB::transaction(function () use ($owner, $business, $package) {
            $business = Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            $keywords = app(SeoKeywordManager::class);
            $targets = app(SeoRankTargetManager::class);
            $ids = [];

            foreach ($package['phrases'] as $phrase) {
                $keyword = SeoKeyword::query()->where('business_id', $business->id)->whereNull('business_location_id')
                    ->where('phrase_normalized', SeoPhraseNormalizer::normalize($phrase))->first();
                $approval = new self((int) $owner->id, $business, ['keyword' => $keyword?->id, 'phrase' => $keyword?->phrase ?? $phrase]
                    + array_diff_key($package, array_flip(['phrases', 'monthly_micros'])));
                $keyword = $keywords->agencyKeyword($approval);
                // The stored phrase is the canonical one the keyword manager kept.
                $approval = new self($approval->actor, $business, ['phrase' => $keyword->phrase] + $approval->terms);
                $ids[] = (int) $targets->startAgencyTracking($approval, $keyword)->id;
            }

            return $ids;
        });
    }

    /**
     * Stop agency-funded targets (rollback, unlink). Only targets this agency's approval created are touched; the
     * client's own tracking and all history stay.
     *
     * @param  list<int>|null  $ids  null = every agency-funded target of the relationship
     */
    public static function stop(int $linkId, ?array $ids = null): int
    {
        $stopped = 0;
        $targets = SeoRankTarget::query()->whereNotNull('agency_approval')->where('tracking_state', 'tracking')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->get();
        foreach ($targets as $target) {
            if ((int) ($target->agency_approval['link'] ?? 0) === $linkId) {
                $target->forceFill(['tracking_state' => 'stopped', 'stopped_at' => now('UTC'), 'next_check_at' => null])->save();
                $stopped++;
            }
        }

        return $stopped;
    }

    /** Record the owner's newly chosen check frequency on the searches they already approved for this client. */
    public static function recadence(\App\Models\Workspace $agency, Business $business, int $days): void
    {
        foreach (SeoRankTarget::query()->where('business_id', $business->id)->whereNotNull('agency_approval')->get() as $target) {
            if ((int) ($target->agency_approval['agency'] ?? 0) === (int) $agency->id) {
                $target->forceFill(['agency_approval' => ['days' => $days] + $target->agency_approval])->save();
            }
        }
    }

    /** May a paid check of this target still run under what the agency approved? Targets without terms are not ours. */
    public static function covers(SeoRankTarget $target, Business $business, SeoRankPlan $plan, SeoRankTrackingBudget $budget): bool
    {
        if ($target->getRawOriginal('agency_approval') === null) {
            return true;
        }
        $terms = $target->agency_approval;
        $perCheck = app(RankPackage::class)->costPerCheck();
        if (! is_array($terms) || $plan->isTrial || $plan->budgetWorkspaceId !== (int) ($terms['agency'] ?? 0)
            || $plan->monthlyCapMicros > ($terms['cap'] ?? 0) || $plan->cadenceDays < ($terms['days'] ?? PHP_INT_MAX)
            || $perCheck > ($terms['cost'] ?? 0) || $budget->providerKey() !== ($terms['provider'] ?? null)
            || (int) $business->id !== (int) ($terms['business'] ?? 0)
            || $target->keyword?->phrase !== ($terms['phrase'] ?? null)
            || (int) $target->search_location_code !== (int) ($terms['code'] ?? 0)) {
            return false;
        }
        $link = AgencyClientWorkspaceRelationship::query()->whereKey($terms['link'] ?? 0)
            ->where('agency_workspace_id', $plan->budgetWorkspaceId)->where('client_workspace_id', $business->workspace_id)
            ->where('status', 'active')->first();
        $agency = $link?->agencyWorkspace;
        $context = app(AgencySeoContext::class);

        return $agency !== null && (int) $agency->owner_user_id === (int) $target->created_by_user_id
            && $context->eligible($agency)
            && ! $context->paused((int) $agency->id, (int) $business->id)
            && $context->decision((int) $agency->id, (int) $business->id, 'rank_tracking') !== Permissions::DISABLED
            && AgencyBudget::allows((int) $agency->id, (int) $business->id, $perCheck);
    }
}
