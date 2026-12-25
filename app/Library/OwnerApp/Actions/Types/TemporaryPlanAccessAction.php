<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Entitlement\WorkspaceEntitlementOverrideState;
use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Entitlement\PlatformFeatureRegistry;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Grants\TemporaryGrants;
use App\Library\OwnerApp\OwnerAppException;
use App\Models\User;
use App\Repositories\Contracts\WorkspacePlanCatalogRepository;
use App\Repositories\Contracts\WorkspacePlanFeatureRepository;

/**
 * "Give them Growth for 30 days": temporary feature overrides for what that plan includes and theirs does not. The
 * assigned plan, price and Stripe subscription are not touched, so it is safe on a paying account too.
 */
class TemporaryPlanAccessAction extends WorkspaceAction
{
    public function __construct(
        EntitlementManager $entitlements,
        private readonly TemporaryGrants $grants,
        private readonly WorkspacePlanCatalogRepository $catalogs,
        private readonly WorkspacePlanFeatureRepository $planFeatures,
    ) {
        parent::__construct($entitlements);
    }

    public function key(): string
    {
        return 'owner_temporary_plan_access';
    }

    public function description(): string
    {
        return 'Give an account the features of a higher plan for a number of days';
    }

    public function rules(): array
    {
        return $this->baseRules() + [
            'tier' => ['required', 'in:core,growth,agency'],
            'days' => ['required', 'integer', 'between:1,365'],
        ];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $workspace = $this->workspace($args['workspace']);
        $summary = $this->summary($workspace);

        if (! $summary->isAssigned || $summary->status?->value !== 'active') {
            throw new OwnerAppException('refused', 'The account needs an active plan first. Grant a trial or complimentary access.');
        }

        if ($summary->lockedAt !== null) {
            throw new OwnerAppException('refused', 'The account is locked, so extra features would not be usable. Restore access or extend the trial first.');
        }

        $catalog = $this->catalogs->findByTier(WorkspacePlanTier::from($args['tier']))
            ?? throw new OwnerAppException('refused', 'That plan does not exist.');
        $keys = $this->planFeatures->featureKeysForCatalog($catalog)->map(fn ($k) => (string) ($k instanceof \BackedEnum ? $k->value : $k))
            ->filter(fn ($k) => PlatformFeatureRegistry::isAvailable($k)
                && ! in_array($k, $summary->planFeatureKeys, true)
                && ! isset($summary->overrides[$k]))
            ->values()->all();

        if ($keys === []) {
            throw new OwnerAppException('refused', 'There is nothing to add: the account already has every ' . $catalog->display_name
                . ' feature, or has its own override for the rest.');
        }

        $expires = now()->addDays((int) $args['days'])->startOfSecond();

        return new ActionPlan(
            title: 'Give ' . $workspace->name . ' ' . $catalog->display_name . ' features for ' . $args['days'] . ' days',
            lines: [
                ['label' => 'Account', 'value' => $workspace->name],
                ['label' => 'Current plan', 'value' => (string) $summary->tierDisplayName],
                ['label' => 'Added until ' . $this->date($expires), 'value' => implode(', ', array_map(fn ($k) => str_replace('_', ' ', $k), $keys))],
                $this->accessNow($workspace),
                ['label' => 'Access after', 'value' => 'The same plan plus the features above until ' . $this->date($expires) . ', then as it is today.'],
                $this->billingLine($workspace),
            ],
            warnings: ['Business and location limits stay those of the current plan.'],
            state: $this->state($workspace),
            before: ['overrides' => []],
            after: ['allowed' => $keys, 'expires_at' => $expires->toIso8601String()],
            subjectType: 'workspace',
            subjectRef: $workspace->uid,
            apply: function () use ($workspace, $keys, $expires, $owner, $args, $catalog): string {
                $changes = [];

                foreach ($keys as $key) {
                    $this->entitlements->createOrChangeOverride($workspace, PlatformFeature::from($key), WorkspaceEntitlementOverrideState::Allow, (int) $owner->id, $args['reason']);
                    $changes[$key] = ['previous' => null, 'applied' => WorkspaceEntitlementOverrideState::Allow->value];
                }

                $this->grants->record($workspace, TemporaryGrants::OVERRIDES, $catalog->display_name . ' features', ['features' => $changes], $expires, $args['reason'], (int) $owner->id);

                return $catalog->display_name . ' features are on until ' . $this->date($expires) . '.';
            },
        );
    }
}
