<?php

namespace App\Library\OwnerApp\Accounts;

use App\Enums\Entitlement\WorkspacePlanAssignmentStatus;
use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Entitlement\CustomerAccountAccessResolver;
use App\Library\PlatformOwner\AccountDeletion\PermanentlyDeletedAccounts;
use App\Library\OwnerApp\Stats\OwnerMetrics;
use App\Models\Business;
use App\Models\MobileDevice;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspacePlanAssignment;
use App\Models\WorkspaceMembership;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Account list for the Owner app. An "account" is a Workspace (a Business lives in exactly one; an agency is a
 * Workspace on the Agency tier). Read-only; every list is paginated and every lookup is batched.
 *
 * "Last active" is the latest web sign-in (users.last_access_at) or mobile-app contact (mobile_devices.last_seen_at)
 * of the owner or any active member.
 */
class OwnerAccountDirectory
{
    public const PER_PAGE = 25;

    public const FILTERS = ['all', 'trials', 'trial_expiring', 'complimentary', 'suspended', 'locked', 'agencies', 'inactive', 'no_plan', 'paying'];

    public function __construct(private readonly CustomerAccountAccessResolver $access)
    {
    }

    /** @param array{q?: ?string, filter?: ?string, days?: ?int, timezone?: ?string} $params */
    public function accounts(array $params): array
    {
        $query = Workspace::query()->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'workspaces.id'));
        $filter = $params['filter'] ?? 'all';
        $tz = $params['timezone'] ?? 'UTC';
        $term = trim((string) ($params['q'] ?? ''));

        if ($term !== '') {
            $this->search($query, $term);
        }

        $assigned = fn (callable $constraint) => $query->whereIn('workspaces.id', WorkspacePlanAssignment::query()->select('workspace_id')->tap($constraint));
        $activeTrial = fn (Builder $q) => $q->where('status', WorkspacePlanAssignmentStatus::Active->value)
            ->where('is_complimentary', false)->whereNull('grace_started_at')->whereNull('locked_at');

        match ($filter) {
            'trials' => $assigned(fn ($q) => $activeTrial($q)->where('trial_ends_at', '>', now())),
            // days=0 is the rest of today and days=1 "tomorrow", both in the owner's own timezone; days=N means within
            // the next N days from now.
            'trial_expiring' => $assigned(function ($q) use ($activeTrial, $params, $tz) {
                $days = max(0, (int) ($params['days'] ?? 7));
                $activeTrial($q);

                if ($days === 0) {
                    $q->whereBetween('trial_ends_at', [now(), CarbonImmutable::now($tz)->endOfDay()->utc()]);
                } elseif ($days === 1) {
                    $start = CarbonImmutable::now($tz)->addDay()->startOfDay();
                    $q->whereBetween('trial_ends_at', [$start->utc(), $start->endOfDay()->utc()]);
                } else {
                    $q->whereBetween('trial_ends_at', [now(), now()->addDays($days)]);
                }
            }),
            'complimentary' => $assigned(fn ($q) => $q->where('is_complimentary', true)),
            'suspended' => $assigned(fn ($q) => $q->where('status', WorkspacePlanAssignmentStatus::Suspended->value)),
            'locked' => $assigned(fn ($q) => $q->where(fn ($w) => $w->whereNotNull('locked_at')
                ->orWhere('status', '!=', WorkspacePlanAssignmentStatus::Active->value))),
            'agencies' => $assigned(fn ($q) => $q->whereHas('catalog', fn ($c) => $c->where('tier', WorkspacePlanTier::Agency->value))),
            'no_plan' => $query->whereNotIn('workspaces.id', WorkspacePlanAssignment::query()->select('workspace_id')),
            'inactive' => $this->inactive($query, max(1, (int) ($params['days'] ?? 14))),
            'paying' => $query->whereIn('workspaces.id', app(OwnerMetrics::class)->payingSubscriptions()->select('workspace_id')),
            default => null,
        };

        $page = $query->with('owner:id,uid,first_name,last_name,email,status,last_access_at')
            ->orderByDesc('workspaces.id')->paginate(self::PER_PAGE);

        return [
            'items' => $this->rows($page->getCollection()),
            'page' => $page->currentPage(),
            'has_more' => $page->hasMorePages(),
            'total' => $page->total(),
        ];
    }

    /** People search: customer users with their accounts. */
    public function users(?string $term, int $page = 1): array
    {
        $query = User::query()->where('is_admin', false)->tap(fn ($q) => PermanentlyDeletedAccounts::withoutUsers($q));
        $term = trim((string) $term);

        if ($term !== '') {
            $like = $this->like($term);
            $query->where(fn ($w) => $w->where('email', 'like', $like)->orWhere('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)->orWhereRaw("concat(first_name, ' ', coalesce(last_name, '')) like ?", [$like]));
        }

        $result = $query->orderByDesc('id')->paginate(self::PER_PAGE, ['id', 'uid', 'first_name', 'last_name', 'email', 'status', 'email_verified_at', 'last_access_at', 'created_at'], 'page', $page);

        return [
            'items' => $result->getCollection()->map(fn (User $u) => $this->user($u))->values()->all(),
            'page' => $result->currentPage(),
            'has_more' => $result->hasMorePages(),
            'total' => $result->total(),
        ];
    }

    public function user(User $u): array
    {
        $owned = Workspace::query()->where('owner_user_id', $u->id)->get(['uid', 'name'])
            ->map(fn ($w) => ['uid' => $w->uid, 'name' => $w->name, 'role' => 'owner'])->all();
        $member = WorkspaceMembership::query()->where('user_id', $u->id)->where('is_active', true)->with('workspace:id,uid,name')->get()
            ->filter(fn ($m) => $m->workspace !== null)
            ->map(fn ($m) => ['uid' => $m->workspace->uid, 'name' => $m->workspace->name, 'role' => $m->role instanceof \BackedEnum ? $m->role->value : (string) $m->role])
            ->all();

        return [
            'uid' => $u->uid,
            'name' => trim($u->first_name . ' ' . $u->last_name),
            'email' => $u->email,
            'enabled' => (bool) $u->status,
            'verified' => $u->email_verified_at !== null,
            'last_web_sign_in' => $u->last_access_at?->toIso8601String(),
            'created_at' => $u->created_at?->toIso8601String(),
            'accounts' => collect($owned)->concat($member)->unique('uid')->values()->all(),
        ];
    }

    /** @param \Illuminate\Support\Collection<int, Workspace> $workspaces */
    private function rows($workspaces): array
    {
        $ids = $workspaces->pluck('id')->all();
        $assignments = WorkspacePlanAssignment::query()->with('catalog:id,tier,display_name')->whereIn('workspace_id', $ids)->get()->keyBy('workspace_id');
        $subs = PlatformSubscription::query()->whereIn('workspace_id', $ids)->get(['workspace_id', 'status'])->keyBy('workspace_id');
        $businesses = Business::query()->whereIn('workspace_id', $ids)->get(['uid', 'workspace_id', 'name'])->groupBy('workspace_id');
        $lastActive = $this->lastActive($workspaces);

        return $workspaces->map(function (Workspace $w) use ($assignments, $subs, $businesses, $lastActive) {
            $a = $assignments->get($w->id);

            return [
                'uid' => $w->uid,
                'name' => $businesses->get($w->id)?->first()?->name ?: $w->name,
                'account_name' => $w->name,
                'owner' => ['name' => trim(($w->owner?->first_name ?? '') . ' ' . ($w->owner?->last_name ?? '')), 'email' => $w->owner?->email],
                'plan' => $a?->catalog?->display_name,
                'tier' => $a?->catalog?->tier?->value,
                // The customer's own lifecycle, from the one canonical decision table (a managing agency's lock is shown on the detail page).
                'access' => $a === null ? 'no_plan' : $this->access->decideFromAssignmentFacts($a->status, $a->trial_ends_at, $a->grace_started_at, $a->locked_at)->state->value,
                'trial_ends_at' => $a?->trial_ends_at?->toIso8601String(),
                'grace' => $a?->grace_started_at !== null,
                'complimentary' => (bool) ($a?->is_complimentary),
                'subscription_status' => $subs->get($w->id)?->status?->value,
                'last_active_at' => $lastActive[$w->id] ?? null,
            ];
        })->values()->all();
    }

    /** @return array<int, string> workspace id => ISO time */
    public function lastActive($workspaces): array
    {
        $ids = $workspaces->pluck('id')->all();
        $users = [];

        foreach ($workspaces as $w) {
            $users[$w->id][(int) $w->owner_user_id] = true;
        }

        foreach (WorkspaceMembership::query()->whereIn('workspace_id', $ids)->where('is_active', true)->get(['workspace_id', 'user_id']) as $m) {
            $users[$m->workspace_id][(int) $m->user_id] = true;
        }

        $allUsers = collect($users)->flatMap(fn ($u) => array_keys($u))->unique()->values()->all();
        $web = User::query()->whereIn('id', $allUsers)->pluck('last_access_at', 'id');
        $phone = MobileDevice::query()->whereIn('user_id', $allUsers)->selectRaw('user_id, max(last_seen_at) as seen')->groupBy('user_id')->pluck('seen', 'user_id');
        $result = [];

        foreach ($users as $workspaceId => $members) {
            $latest = collect(array_keys($members))
                ->flatMap(fn ($id) => [$web->get($id), $phone->get($id)])
                ->filter()->map(fn ($t) => CarbonImmutable::parse($t))->max();

            if ($latest !== null) {
                $result[$workspaceId] = $latest->toIso8601String();
            }
        }

        return $result;
    }

    /** Accounts where nobody signed in (web) or used the mobile app in the last N days, including never. */
    public function inactiveCount(int $days = 14): int
    {
        $query = Workspace::query()->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'workspaces.id'));
        $this->inactive($query, $days);

        return $query->count();
    }

    private function inactive(Builder $query, int $days): void
    {
        $since = now()->subDays($days);
        $recent = User::query()->select('users.id')->where(fn ($w) => $w->where('last_access_at', '>=', $since)
            ->orWhereIn('users.id', MobileDevice::query()->select('user_id')->where('last_seen_at', '>=', $since)));

        $query->where('workspaces.created_at', '<', $since)
            ->whereNotIn('workspaces.owner_user_id', $recent)
            ->whereNotIn('workspaces.id', WorkspaceMembership::query()->select('workspace_id')->where('is_active', true)->whereIn('user_id', clone $recent));
    }

    private function search(Builder $query, string $term): void
    {
        $like = $this->like($term);

        $query->where(function ($w) use ($like, $term) {
            $w->where('workspaces.name', 'like', $like)
                ->orWhere('workspaces.uid', $term)
                ->orWhereIn('workspaces.id', Business::query()->select('workspace_id')
                    ->where(fn ($b) => $b->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('uid', $term)))
                ->orWhereIn('workspaces.owner_user_id', User::query()->select('id')
                    ->where(fn ($u) => $u->where('email', 'like', $like)->orWhereRaw("concat(first_name, ' ', coalesce(last_name, '')) like ?", [$like])));
        });
    }

    private function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }
}
