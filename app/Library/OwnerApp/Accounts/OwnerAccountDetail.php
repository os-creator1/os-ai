<?php

namespace App\Library\OwnerApp\Accounts;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Entitlement\WorkspaceEntitlementOverrideState;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Entitlement\PlatformFeatureRegistry;
use App\Library\Entitlement\WorkspaceModuleCatalog;
use App\Library\PlatformOwner\ServiceSwitches;
use App\Library\PlatformOwner\WorkspaceSupportReader;
use App\Models\BusinessUsageLedgerEntry;
use App\Models\OwnerApp\OwnerTemporaryGrant;
use App\Models\PlatformAdminAction;
use App\Models\PlatformSubscriptionEvent;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * One account for the Owner app. The access, plan, subscription, member and business picture is
 * WorkspaceSupportReader's (the web support cockpit's own read model); this only shapes it for the phone and adds
 * billing history, module access and temporary grants. Nothing secret is selected.
 */
class OwnerAccountDetail
{
    public function __construct(
        private readonly WorkspaceSupportReader $support,
        private readonly EntitlementManager $entitlements,
        private readonly OwnerAccountDirectory $directory,
    ) {
    }

    public function show(Workspace $workspace): array
    {
        $data = $this->support->forWorkspace($workspace);
        $decision = $data['decision'];
        $summary = $data['summary'];
        $subscription = $data['subscription'];
        $owner = $workspace->owner;
        $businessUids = collect($data['businesses'])->map(fn ($r) => $r['business']->uid)->all();

        return [
            'uid' => $workspace->uid,
            'name' => $workspace->name,
            'enabled' => (bool) $workspace->is_active,
            'created_at' => $workspace->created_at?->toIso8601String(),
            'last_active_at' => $this->directory->lastActive(collect([$workspace]))[$workspace->id] ?? null,
            'owner' => $owner ? $this->directory->user($owner) : null,
            'access' => ['state' => $decision->state->value, 'locked' => $decision->isLocked(), 'reason' => $decision->reason],
            'mismatch' => $data['mismatch'],
            'plan' => [
                'assigned' => $summary->isAssigned,
                'tier' => $summary->tier?->value,
                'name' => $summary->tierDisplayName,
                'status' => $summary->status?->value,
                'complimentary' => (bool) $summary->isComplimentary,
                'trial_ends_at' => $summary->trialEndsAt?->toIso8601String(),
                'grace_started_at' => $summary->graceStartedAt?->toIso8601String(),
                'locked_at' => $summary->lockedAt?->toIso8601String(),
            ],
            'subscription' => $subscription === null ? null : [
                'status' => $subscription->status?->value,
                'plan' => $subscription->catalog?->display_name,
                'live' => $subscription->status !== null && ! $subscription->status->isTerminal()
                    && $subscription->provider_subscription_id !== null,
                'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                'canceled_at' => $subscription->canceled_at?->toIso8601String(),
            ],
            'billing' => $this->billing($workspace, $subscription?->id, collect($data['businesses'])->map(fn ($r) => $r['business']->id)->all()),
            'businesses' => collect($data['businesses'])->map(fn ($r) => [
                'uid' => $r['business']->uid,
                'name' => $r['business']->name,
                'status' => $r['business']->status?->value,
                'email' => $r['business']->email,
                'onboarding' => $this->onboarding($r['business']),
                'locations' => $r['locations'],
                'google_connected' => $r['google'] !== null,
                'payments_connected' => $r['stripe'] !== null,
                'email_connected' => $r['email'] !== null,
            ])->values()->all(),
            'members' => $data['memberships']->map(fn ($m) => [
                'user_uid' => $m->user?->uid,
                'name' => trim(($m->user?->first_name ?? '') . ' ' . ($m->user?->last_name ?? '')),
                'email' => $m->user?->email,
                'role' => $m->role instanceof \BackedEnum ? $m->role->value : (string) $m->role,
                'active' => (bool) $m->is_active,
            ])->values()->all(),
            'agency' => $data['agency'] === null ? null : $this->agency($data['agency']),
            'can_restore_access' => $data['canRestoreAccess'],
            'modules' => $this->modules($workspace, $summary),
            'features' => $this->features($summary),
            'services' => $this->services($workspace),
            'temporary_grants' => OwnerTemporaryGrant::query()->where('workspace_id', $workspace->id)->orderByDesc('id')->limit(10)->get()
                ->map(fn ($g) => ['uid' => $g->uid, 'label' => $g->label, 'status' => $g->status, 'expires_at' => $g->expires_at->toIso8601String(), 'reason' => $g->reason])->all(),
            'activity' => $this->activity($data['recentActions'], array_merge([$workspace->uid], $businessUids, array_filter([$owner?->uid]))),
        ];
    }

    private function onboarding($business): array
    {
        $row = \App\Models\CustomerOnboarding::query()->where('business_id', $business->id)->orderByDesc('id')->first();

        return $row === null ? ['status' => null, 'step' => null, 'completed_at' => null] : [
            'status' => $row->status?->value,
            'step' => $row->current_step?->value,
            'completed_at' => $row->completed_at?->toIso8601String(),
        ];
    }

    private function agency(array $agency): array
    {
        $w = $agency['agencyWorkspace'];

        return ['managed_by' => $w === null ? null : ['uid' => $w->uid, 'name' => $w->name], 'managed_clients' => (int) $agency['managedClients']];
    }

    private function billing(Workspace $workspace, ?int $subscriptionId, array $businessIds): array
    {
        $payments = DB::table('owner_platform_payments')->where('workspace_id', $workspace->id)->orderByDesc('occurred_at')->limit(20)->get()
            ->map(fn ($p) => ['type' => 'subscription_invoice', 'outcome' => $p->outcome, 'amount_minor' => (int) $p->amount_minor,
                'currency' => $p->currency_code, 'at' => \Carbon\Carbon::parse($p->occurred_at)->toIso8601String()])->all();

        $events = $subscriptionId === null ? [] : PlatformSubscriptionEvent::query()->where('platform_subscription_id', $subscriptionId)
            ->orderByDesc('id')->limit(15)->get(['event_type', 'state', 'created_at'])
            ->map(fn ($e) => ['type' => $e->event_type, 'state' => $e->state?->value, 'at' => $e->created_at?->toIso8601String()])->all();

        $usage = $businessIds === [] ? [] : BusinessUsageLedgerEntry::query()->with('currency:id,code')->whereIn('business_id', $businessIds)
            ->whereIn('entry_type', ['paid_top_up', 'auto_recharge', 'refund', 'manual_credit', 'promotional_credit'])
            ->orderByDesc('id')->limit(15)->get()
            ->map(fn ($e) => ['type' => $e->entry_type instanceof \BackedEnum ? $e->entry_type->value : (string) $e->entry_type,
                'amount_micro' => (int) $e->gross_amount_micro, 'currency' => $e->currency?->code, 'at' => $e->created_at?->toIso8601String()])->all();

        return ['invoices' => $payments, 'provider_events' => $events, 'usage_wallet' => $usage];
    }

    private function modules(Workspace $workspace, $summary): array
    {
        $disabled = $this->entitlements->businessDisabledFeatureKeysForWorkspace($workspace);
        $overrides = $summary->overrides;

        return collect(WorkspaceModuleCatalog::modules())->map(function (array $module, string $id) use ($summary, $overrides, $disabled) {
            $effective = WorkspaceModuleCatalog::effective($id, $summary, $disabled);

            return [
                'id' => $id,
                'label' => $module['label'],
                'description' => $module['description'],
                'in_plan' => array_intersect($module['keys'], $summary->planFeatureKeys) !== [],
                'override' => WorkspaceModuleCatalog::storedState($id, $overrides),
                'effective' => $effective['on'],
                'reason' => $effective['reason'],
                'restricted_for' => $effective['restricted'],
                'can_enable' => WorkspaceModuleCatalog::canEnable($id),
            ];
        })->values()->all();
    }

    /** Calling, SMS, email and AI: on by default, unless this account's switch is off. */
    private function services(Workspace $workspace): array
    {
        $blocks = ServiceSwitches::active($workspace->id);

        return collect(ServiceSwitches::LABELS)->map(fn (string $label, string $key) => [
            'key' => $key,
            'label' => $label,
            'inherited' => true,
            'override' => isset($blocks[$key]) ? 'off' : null,
            'effective' => ! isset($blocks[$key]) && (bool) $workspace->is_active,
            'expires_at' => ($blocks[$key] ?? null)?->expires_at?->toIso8601String(),
            'reason' => ($blocks[$key] ?? null)?->reason,
        ])->values()->all();
    }

    /** Every platform feature key: what the plan gives, what is overridden, and the result. */
    private function features($summary): array
    {
        $lifecycleOk = $summary->isAssigned && $summary->status?->value === 'active';

        // A key a module already switches is shown once, as that module.
        $inModule = collect(WorkspaceModuleCatalog::modules())->pluck('keys')->flatten()->all();

        return array_map(function (PlatformFeature $f) use ($summary, $lifecycleOk, $inModule) {
            $inPlan = in_array($f->value, $summary->planFeatureKeys, true);
            $override = $summary->overrides[$f->value] ?? null;
            $available = PlatformFeatureRegistry::isAvailable($f->value);
            $entitled = $override !== null ? $override === WorkspaceEntitlementOverrideState::Allow : $inPlan;

            return [
                'key' => $f->value,
                'in_module' => in_array($f->value, $inModule, true),
                'available' => $available,
                'in_plan' => $inPlan,
                'override' => $override?->value,
                'effective' => $available && $lifecycleOk && $entitled,
            ];
        }, PlatformFeature::cases());
    }

    private function activity(iterable $transitions, array $refs): array
    {
        $entitlement = collect($transitions)->map(fn ($t) => [
            'source' => 'entitlement', 'label' => $t->transition_type->value, 'detail' => $t->feature_key,
            'reason' => $t->reason, 'at' => $t->created_at?->toIso8601String(),
        ]);
        $admin = PlatformAdminAction::query()->whereIn('subject_ref', $refs)->orderByDesc('id')->limit(15)->get()->map(fn ($a) => [
            'source' => 'admin', 'label' => $a->action, 'detail' => $a->summary, 'reason' => $a->reason, 'at' => $a->created_at?->toIso8601String(),
        ]);

        return $entitlement->concat($admin)->sortByDesc('at')->take(20)->values()->all();
    }
}
