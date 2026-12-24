<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Enums\Opportunity\OpportunityFreshness;
use App\Enums\Opportunity\OpportunityStatus;
use App\Library\Growth\GrowthRuleRegistry;
use App\Library\PlatformOwner\PlatformOwnerAuthority;
use App\Models\Opportunity;

/**
 * For the private owner surface (Session 2): how many Businesses have each
 * kind of problem open. Aggregate counts only — no Business, person, record or
 * amount. Refuses anyone PlatformOwnerAuthority does not accept.
 */
class PlatformInsights
{
    public function __construct(private readonly PlatformOwnerAuthority $authority)
    {
    }

    /** @return array<int, array{type: string, title: string, businesses: int, findings: int}> */
    public function summary(int $actorUserId): array
    {
        $this->authority->assertAdministrator($actorUserId);

        return Opportunity::query()
            ->whereIn('worker_key', GrowthRuleRegistry::workerKeys())
            ->where('freshness', OpportunityFreshness::Current->value)
            ->whereIn('status', [OpportunityStatus::Open->value, OpportunityStatus::AwaitingApproval->value])
            ->groupBy('type')
            ->selectRaw('type, COUNT(DISTINCT business_id) AS businesses, COUNT(*) AS findings')
            ->orderByDesc('businesses')
            ->get()
            ->filter(fn ($r) => GrowthRuleRegistry::find($r->type) !== null)
            ->map(fn ($r) => [
                'type' => (string) $r->type,
                'title' => GrowthRuleRegistry::find($r->type)->definition()->title,
                'businesses' => (int) $r->businesses,
                'findings' => (int) $r->findings,
            ])
            ->values()
            ->all();
    }
}
