<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Entitlement\WorkspaceEntitlementOverrideState as State;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Entitlement\PlatformFeatureRegistry;
use App\Library\Entitlement\WorkspaceModuleCatalog;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Grants\TemporaryGrants;
use App\Library\OwnerApp\OwnerAppException;
use App\Models\OwnerApp\OwnerTemporaryGrant;
use App\Models\User;

/** Turn one module, or one feature key, on, off or back to the plan's default; optionally for a number of days. */
class EntitlementAction extends WorkspaceAction
{
    public function __construct(EntitlementManager $entitlements, private readonly TemporaryGrants $grants)
    {
        parent::__construct($entitlements);
    }

    public function key(): string
    {
        return 'owner_set_module';
    }

    public function description(): string
    {
        return 'Enable, disable or reset a module or feature for an account';
    }

    public function rules(): array
    {
        return $this->baseRules() + [
            'module' => ['nullable', 'string', 'required_without:feature'],
            'feature' => ['nullable', 'string', 'required_without:module'],
            'state' => ['required', 'in:default,enabled,disabled'],
            'days' => ['nullable', 'integer', 'between:1,365'],
        ];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $workspace = $this->workspace($args['workspace']);
        $summary = $this->summary($workspace);
        $state = $args['state'];
        $days = isset($args['days']) ? (int) $args['days'] : null;

        $all = ($args['module'] ?? null) === 'all';
        $endFirst = [];

        if ($all) {
            if ($state === 'disabled') {
                throw new OwnerAppException('refused', 'Disabling every module at once is not offered. Suspend the account instead.');
            }

            $label = $state === 'enabled' ? 'All eligible modules' : 'Standard plan permissions';

            if ($state === 'enabled') {
                $targets = [];

                foreach (array_keys(WorkspaceModuleCatalog::modules()) as $id) {
                    if (! WorkspaceModuleCatalog::canEnable($id)) {
                        continue;
                    }

                    foreach (WorkspaceModuleCatalog::targetOverrides($id, 'enabled') as $key => $target) {
                        // What the plan already includes needs no override, only the removal of one that blocks it.
                        $targets[$key] = in_array($key, $summary->planFeatureKeys, true) ? null : $target;
                    }
                }
            } else {
                $targets = array_fill_keys(array_keys($summary->overrides), null);
                $endFirst = OwnerTemporaryGrant::query()->where('workspace_id', $workspace->id)
                    ->where('status', OwnerTemporaryGrant::ACTIVE)->where('kind', TemporaryGrants::OVERRIDES)->get()->all();

                // Ending a grant puts its earlier value back, which may be a block: those keys are cleared too.
                foreach ($endFirst as $grant) {
                    $targets += array_fill_keys(array_keys($grant->changes['features'] ?? []), null);
                }
            }
        } elseif (isset($args['module'])) {
            if (! WorkspaceModuleCatalog::has($args['module'])) {
                throw new OwnerAppException('refused', 'Unknown module.');
            }

            if ($state === 'enabled' && ! WorkspaceModuleCatalog::canEnable($args['module'])) {
                throw new OwnerAppException('refused', 'That module is not available on the platform yet.');
            }

            $label = WorkspaceModuleCatalog::modules()[$args['module']]['label'];
            $targets = WorkspaceModuleCatalog::targetOverrides($args['module'], $state);
        } else {
            $feature = PlatformFeature::tryFrom($args['feature']) ?? throw new OwnerAppException('refused', 'Unknown feature.');

            if ($state === 'enabled' && ! PlatformFeatureRegistry::isAvailable($feature->value)) {
                throw new OwnerAppException('refused', 'That feature is not available on the platform yet.');
            }

            $label = ucfirst(str_replace('_', ' ', $feature->value));
            $targets = [$feature->value => match ($state) {
                'enabled' => State::Allow,
                'disabled' => State::Deny,
                default => null,
            }];
        }

        $changes = [];

        foreach ($targets as $key => $target) {
            $previous = ($summary->overrides[$key] ?? null)?->value;

            if ($previous !== $target?->value) {
                $changes[$key] = ['previous' => $previous, 'applied' => $target?->value];
            }
        }

        // Checked against every key, changed or not: repeating a temporary value "permanently" must not be undone later.
        $restore = $all && $state === 'default';

        if (! $restore && array_intersect(array_keys($targets), $this->grants->activeFeatureKeys($workspace->id)) !== []) {
            throw new OwnerAppException('temporary_grant_active', 'This has temporary access running. End that first, then change it.');
        }

        if ($changes === [] && $endFirst === []) {
            throw new OwnerAppException('refused', 'It is already set that way.');
        }

        if ($days !== null && $state === 'default') {
            throw new OwnerAppException('refused', 'Resetting to the plan default cannot be temporary.');
        }

        $expires = $days === null ? null : now()->addDays($days)->startOfSecond();
        $words = ['default' => 'Plan default', 'enabled' => 'Enabled', 'disabled' => 'Disabled'];

        $names = fn (?State $wanted) => implode(', ', array_map(fn ($k) => str_replace('_', ' ', $k),
            array_keys(array_filter($changes, fn ($c) => $c['applied'] === $wanted?->value))));

        return new ActionPlan(
            title: $words[$state] . ': ' . $label . ' for ' . $workspace->name,
            lines: [
                ['label' => 'Account', 'value' => $workspace->name],
                ['label' => 'Module', 'value' => $label],
                ['label' => 'New setting', 'value' => $words[$state]],
                $this->accessNow($workspace),
                ['label' => 'Features that change', 'value' => implode('. ', array_filter([
                    $names(State::Allow) === '' ? null : 'Switched on: ' . $names(State::Allow),
                    $names(State::Deny) === '' ? null : 'Switched off: ' . $names(State::Deny),
                    $names(null) === '' ? null : 'Back to the plan: ' . $names(null),
                ]))],
                ['label' => 'Ends', 'value' => $expires === null ? 'Stays until changed' : $this->date($expires) . ' (then back to today\'s setting)'],
                $this->billingLine($workspace),
            ],
            warnings: array_values(array_filter([
                $state === 'disabled' ? 'People using this account lose access to it immediately. Their data is kept.' : null,
                $restore ? 'Every extra feature and block set for this account is removed, including temporary access. Service switches stay as they are.' : null,
                $summary->lockedAt !== null ? 'The account is locked, so it cannot use any module until access is restored.' : null,
            ])),
            state: $this->state($workspace),
            before: ['overrides' => array_map(fn ($c) => $c['previous'], $changes)],
            after: ['overrides' => array_map(fn ($c) => $c['applied'], $changes), 'expires_at' => $expires?->toIso8601String()],
            subjectType: 'workspace',
            subjectRef: $workspace->uid,
            apply: function () use ($workspace, $args, $targets, $changes, $expires, $owner, $label, $state, $words, $all, $endFirst): string {
                $actor = (int) $owner->id;

                if ($all) {
                    foreach ($endFirst as $grant) {
                        $this->grants->end($grant, OwnerTemporaryGrant::REVOKED, $actor);
                    }

                    $current = $this->summary($workspace)->overrides;

                    foreach ($targets as $key => $target) {
                        $feature = PlatformFeature::from($key);

                        if ($target !== null) {
                            $this->entitlements->createOrChangeOverride($workspace, $feature, $target, $actor, $args['reason']);
                        } elseif (isset($current[$key])) {
                            $this->entitlements->revertOverride($workspace, $feature, $actor);
                        }
                    }
                } elseif (isset($args['module'])) {
                    $this->entitlements->applyWorkspaceModuleAccess($workspace, [$args['module'] => $state], $actor, $args['reason']);
                } else {
                    $feature = PlatformFeature::from($args['feature']);
                    $target = $targets[$feature->value];
                    $target === null
                        ? $this->entitlements->revertOverride($workspace, $feature, $actor)
                        : $this->entitlements->createOrChangeOverride($workspace, $feature, $target, $actor, $args['reason']);
                }

                if ($expires !== null) {
                    $this->grants->record($workspace, TemporaryGrants::OVERRIDES, $label . ' ' . strtolower($words[$state]), ['features' => $changes], $expires, $args['reason'], $actor);
                }

                return $label . ': ' . strtolower($words[$state]) . ($expires === null ? '.' : ' until ' . $this->date($expires) . '.');
            },
        );
    }
}
