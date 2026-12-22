<?php

namespace App\Library\AgencySeo;

use App\Enums\Seo\SeoRankCheckType;
use App\Library\Seo\Rank\SeoRankEntitlement;
use App\Library\Seo\Rank\SeoRankLocationCatalog;
use App\Library\Seo\Rank\SeoRankTrackingBudget;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\SeoRankTarget;

/**
 * The one keyword tracking package proposed for a client: searches not tracked yet (never replacing any), with the exact
 * recurring cost. When tracking cannot be bought, the package says why instead of being approvable.
 */
final class RankPackage
{
    public function __construct(
        private readonly SeoRankEntitlement $entitlement,
        private readonly SeoRankTrackingBudget $budget,
        private readonly SeoRankLocationCatalog $catalog,
    ) {}

    /** Cost of one check of one search (both check types), from the configured provider price facts. */
    public function costPerCheck(): int
    {
        return array_sum(array_map(fn (SeoRankCheckType $type) => $this->budget->estimateMicros($type), SeoRankCheckType::cases()));
    }

    public function monthlyCost(int $searches, int $cadenceDays): int
    {
        return $searches * $this->costPerCheck() * (int) ceil(30 / max(1, $cadenceDays));
    }

    /** @return array<string, mixed>|null null when there is nothing to add */
    public function build(AgencyClientWorkspaceRelationship $link, Business $business, array $facts, ?int $max = null): ?array
    {
        $plan = $this->entitlement->planFor($business);
        $tracked = SeoRankTarget::query()->where('business_id', $business->id)->where('tracking_state', 'tracking')->count();
        $room = min(KeywordResearch::MAX, $max ?? KeywordResearch::MAX) - $tracked;
        if ($plan !== null) {
            $room = min($room, $plan->trackedTargets - $tracked);
        }

        // A search the client or the agency stopped tracking is never proposed again.
        $seen = SeoRankTarget::query()->where('business_id', $business->id)->with('keyword:id,phrase')->get()
            ->map(fn ($t) => mb_strtolower((string) $t->keyword?->phrase))->all();
        $phrases = array_values(array_filter(array_column(KeywordResearch::candidates($facts), 'phrase'),
            fn (string $p): bool => ! in_array(mb_strtolower($p), $seen, true)));
        $phrases = array_slice($phrases, 0, max(0, $room));
        if ($phrases === []) {
            return null;
        }

        $days = $plan?->cadenceDays ?? 7;
        $base = ['phrases' => $phrases, 'days' => $days, 'monthly_micros' => $this->monthlyCost(count($phrases), $days)];

        $city = $facts['locations'][0]['city'] ?? null;
        $country = $facts['locations'][0]['country'] ?? null;
        $area = $city ? $this->catalog->search(explode(',', $city)[0].',', 5)->where('country_iso', $country)->values() : collect();

        $blocked = match (true) {
            ! $this->budget->enabled() => 'Paid rank tracking is switched off or the provider is not configured.',
            $plan === null || $plan->isTrial || $plan->budgetWorkspaceId !== (int) $link->agency_workspace_id => 'The plan does not include agency-funded rank tracking for this client.',
            $plan->trackedTargets < 1 || $plan->monthlyCapMicros <= 0 => 'The plan has no tracking allowance.',
            ! $this->budget->businessMaySpend($business) || $this->budget->isPausedBySpend($business) => 'The rank tracking spend limit is reached.',
            $area->count() !== 1 => 'No single matching search area: choose it on the client\'s Keywords page.',
            default => null,
        };
        if ($blocked !== null) {
            return $base + ['blocked' => $blocked];
        }

        return $base + [
            'agency' => (int) $link->agency_workspace_id, 'link' => (int) $link->id, 'business' => (int) $business->id,
            'code' => (int) $area[0]->location_code, 'area' => (string) $area[0]->location_name,
            'provider' => $this->budget->providerKey(), 'cost' => $this->costPerCheck(), 'cap' => $plan->monthlyCapMicros,
        ];
    }
}
