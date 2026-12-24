<?php

namespace App\Library\OwnerApp\Insights;

use App\Enums\Entitlement\WorkspacePlanAssignmentStatus;
use App\Library\OwnerApp\Accounts\OwnerAccountDirectory;
use App\Library\OwnerApp\Health\OwnerHealth;
use App\Library\PlatformOwner\AccountDeletion\PermanentlyDeletedAccounts;
use App\Models\Business;
use App\Models\PlatformSubscription;
use App\Models\Workspace;
use App\Models\WorkspacePlanAssignment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Who needs the owner's attention, from stored records only. Two sections come from other modules and are used only
 * when those modules are installed: guided-setup analytics (App\Library\GuidedSetup, PR #894) and the platform
 * problem counts (App\Library\Insights\PlatformInsights, PR #893). A section that cannot be computed reports
 * `available: false` with the reason, never zeros.
 */
class OwnerBusinessInsights
{
    private const ITEMS = 25;

    private const INACTIVE_DAYS = 14;

    private const TRIAL_WINDOW_DAYS = 7;

    private const GUIDED_PROGRESS = 'App\\Library\\GuidedSetup\\Analytics\\SetupProgress';

    private const GUIDED_SESSION = 'App\\Models\\GuidedSetupSession';

    private const PLATFORM_INSIGHTS = 'App\\Library\\Insights\\PlatformInsights';

    /** table => [label, constraint column => allowed values] */
    private const ADOPTION = [
        'contacts' => ['Contacts', []],
        'chat_boxes' => ['Conversations', []],
        'crm_opportunities' => ['Opportunities', []],
        'forms' => ['Forms', []],
        'automation_workflows' => ['Automations (published)', ['status' => ['published']]],
        'websites' => ['Website (published)', ['status' => ['published']]],
        'business_documents' => ['Proposals, contracts and invoices', []],
        'business_stripe_connections' => ['Payments connected', ['status' => ['active']]],
        'business_google_connections' => ['Google connected', ['state' => ['active']]],
        'business_email_accounts' => ['Email connected', ['state' => ['active']]],
    ];

    /** table => [label, state column, values that mean the customer has to fix something] */
    private const INTEGRATIONS = [
        'business_google_connections' => ['Google', 'state', ['revoked']],
        'business_meta_connections' => ['Meta Ads', 'state', ['expired', 'revoked']],
        'business_email_accounts' => ['Email', 'state', ['revoked']],
        'business_stripe_connections' => ['Stripe payments', 'status', ['restricted']],
    ];

    public function __construct(private readonly OwnerAccountDirectory $directory, private readonly OwnerHealth $health)
    {
    }

    public function report(int $actorUserId): array
    {
        $broken = $this->section(fn () => $this->brokenIntegrations());
        $inactive = $this->section(fn () => $this->inactive());
        $trials = $this->section(fn () => $this->trials());
        $onboarding = $this->section(fn () => $this->onboarding());

        $attention = $this->section(fn () => $this->attention($broken, $trials, $inactive));
        // The full lists exist only to build `attention`; the phone gets the first page.
        unset($broken['all'], $trials['all']);

        return [
            'generated_at' => now()->toIso8601String(),
            'onboarding' => $onboarding,
            'guided_setup' => $this->section(fn () => $this->guidedSetup()),
            'inactive' => $inactive,
            'adoption' => $this->section(fn () => $this->adoption()),
            'broken_integrations' => $broken,
            'trial_follow_up' => $trials,
            'attention' => $attention,
            'problems' => $this->section(fn () => $this->platformProblems($actorUserId)),
            'operations' => $this->section(fn () => $this->operations()),
        ];
    }

    private function section(callable $build): array
    {
        try {
            return $build();
        } catch (Throwable $e) {
            report($e);

            return $this->unavailable('This could not be calculated.');
        }
    }

    private function unavailable(string $why): array
    {
        return ['available' => false, 'note' => $why];
    }

    private function businesses()
    {
        return Business::query()->where('status', 'active')->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'businesses.workspace_id'));
    }

    private function onboarding(): array
    {
        $counts = DB::table('customer_onboardings')->whereIn('business_id', $this->businesses()->select('businesses.id'))
            ->selectRaw('status, count(distinct business_id) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $started = (int) $counts->except('not_started')->sum();
        $completed = (int) ($counts['completed'] ?? 0);

        return [
            'available' => true,
            'started' => $started,
            'completed' => $completed,
            'conversion_percent' => $started === 0 ? null : round($completed * 100 / $started, 1),
            'by_status' => $counts->all(),
        ];
    }

    private function guidedSetup(): array
    {
        if (! class_exists(self::GUIDED_PROGRESS) || ! Schema::hasTable('guided_setup_sessions')) {
            return $this->unavailable('Conversational setup is not installed yet.');
        }

        $sessions = (self::GUIDED_SESSION)::query()->where('created_at', '>=', now()->subDays(90))->latest('id')->limit(2000)->get();
        $summary = app(self::GUIDED_PROGRESS)->summary($sessions);

        return ['available' => true, 'window_days' => 90] + $summary;
    }

    private function inactive(): array
    {
        $page = $this->directory->accounts(['filter' => 'inactive', 'days' => self::INACTIVE_DAYS]);

        return [
            'available' => true,
            'days' => self::INACTIVE_DAYS,
            'total' => $page['total'],
            'items' => array_map(fn ($a) => $this->item($a['uid'], $a['name'], $a['last_active_at'] === null ? 'Never signed in' : 'Last seen ' . substr($a['last_active_at'], 0, 10)), array_slice($page['items'], 0, self::ITEMS)),
        ];
    }

    private function adoption(): array
    {
        $total = $this->businesses()->count();

        return [
            'available' => true,
            'businesses' => $total,
            'items' => collect(self::ADOPTION)->map(function (array $spec, string $table) use ($total) {
                [$label, $where] = $spec;
                $query = DB::table($table)->whereIn('business_id', $this->businesses()->select('businesses.id'));

                foreach ($where as $column => $values) {
                    $query->whereIn($column, $values);
                }

                $using = $query->distinct()->count('business_id');

                return ['label' => $label, 'businesses' => $using, 'percent' => $total === 0 ? null : round($using * 100 / $total, 1)];
            })->values()->all(),
        ];
    }

    private function brokenIntegrations(): array
    {
        $rows = collect(self::INTEGRATIONS)->flatMap(function (array $spec, string $table) {
            [$label, $column, $values] = $spec;

            return DB::table($table)->whereIn($column, $values)
                ->whereIn('business_id', $this->businesses()->select('businesses.id'))
                ->get(['business_id', $column . ' as state'])
                ->map(fn ($r) => ['business_id' => (int) $r->business_id, 'detail' => $label . ': ' . $r->state]);
        });
        $businesses = Business::query()->with('workspace:id,uid,name')->whereIn('id', $rows->pluck('business_id'))->get()->keyBy('id');
        $items = $rows->map(fn ($r) => $this->item((string) $businesses[$r['business_id']]->workspace?->uid, (string) $businesses[$r['business_id']]->name, $r['detail']))->values();

        return ['available' => true, 'total' => $items->count(), 'items' => $items->take(self::ITEMS)->all(), 'all' => $items->all()];
    }

    private function trials(): array
    {
        $trials = WorkspacePlanAssignment::query()->where('status', WorkspacePlanAssignmentStatus::Active->value)
            ->where('is_complimentary', false)->whereNull('locked_at')->whereNotNull('trial_ends_at')->where('trial_ends_at', '>', now())
            ->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'workspace_id'))
            ->orderBy('trial_ends_at')->limit(500)->get(['workspace_id', 'trial_ends_at']);
        $workspaces = Workspace::query()->whereIn('id', $trials->pluck('workspace_id'))->get()->keyBy('id');
        $lastActive = $this->directory->lastActive($workspaces->values());
        $onboarded = DB::table('customer_onboardings as o')->join('businesses as b', 'b.id', '=', 'o.business_id')
            ->whereIn('b.workspace_id', $workspaces->keys())->where('o.status', 'completed')->pluck('b.workspace_id')->flip();

        $items = $trials->map(function ($t) use ($workspaces, $lastActive, $onboarded) {
            $workspace = $workspaces[$t->workspace_id] ?? null;

            if ($workspace === null) {
                return null;
            }

            $reasons = [];
            $seen = $lastActive[$workspace->id] ?? null;

            if ($t->trial_ends_at->lte(now()->addDays(self::TRIAL_WINDOW_DAYS))) {
                $reasons[] = 'Ends ' . $t->trial_ends_at->format('M j');
            }

            if ($seen === null || $seen < now()->subDays(self::TRIAL_WINDOW_DAYS)->toIso8601String()) {
                $reasons[] = $seen === null ? 'Never signed in' : 'No sign-in for a week';
            }

            if (! $onboarded->has($workspace->id)) {
                $reasons[] = 'Setup not finished';
            }

            return $reasons === [] ? null : $this->item($workspace->uid, $workspace->name, implode(' · ', $reasons));
        })->filter()->values();

        return ['available' => true, 'total' => $items->count(), 'items' => $items->take(self::ITEMS)->all(), 'all' => $items->all()];
    }

    /** One line per account, with every reason it needs a look. */
    private function attention(array $broken, array $trials, array $inactive): array
    {
        $reasons = [];
        $add = function (string $uid, string $name, string $why) use (&$reasons): void {
            $reasons[$uid] ??= ['uid' => $uid, 'name' => $name, 'why' => []];
            $reasons[$uid]['why'][$why] = true;
        };

        $blocked = WorkspacePlanAssignment::query()->where(fn ($q) => $q->whereNotNull('locked_at')->orWhereNotNull('grace_started_at'))
            ->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'workspace_id'))->limit(500)->get(['workspace_id', 'locked_at']);
        $pastDue = PlatformSubscription::query()->where('status', 'past_due')->limit(500)->pluck('workspace_id');
        $workspaces = Workspace::query()->whereIn('id', $blocked->pluck('workspace_id')->merge($pastDue))->get()->keyBy('id');

        foreach ($blocked as $row) {
            if (isset($workspaces[$row->workspace_id])) {
                $add($workspaces[$row->workspace_id]->uid, $workspaces[$row->workspace_id]->name, $row->locked_at ? 'Locked out' : 'In grace period');
            }
        }

        foreach ($pastDue as $id) {
            if (isset($workspaces[$id])) {
                $add($workspaces[$id]->uid, $workspaces[$id]->name, 'Payment past due');
            }
        }

        foreach ($broken['all'] ?? [] as $item) {
            $add($item['uid'], $item['title'], $item['detail']);
        }

        foreach ($trials['all'] ?? [] as $item) {
            $add($item['uid'], $item['title'], 'Trial: ' . $item['detail']);
        }

        foreach ($inactive['items'] ?? [] as $item) {
            $add($item['uid'], $item['title'], 'No recent sign-in');
        }

        $items = collect($reasons)->sortByDesc(fn ($r) => count($r['why']))
            ->map(fn ($r) => $this->item($r['uid'], $r['name'], implode(' · ', array_keys($r['why']))))->values();

        return ['available' => true, 'total' => $items->count(), 'items' => $items->take(self::ITEMS)->all()];
    }

    private function platformProblems(int $actorUserId): array
    {
        if (! class_exists(self::PLATFORM_INSIGHTS)) {
            return $this->unavailable('Business intelligence is not installed yet.');
        }

        // It applies the platform-owner authority check itself.
        return ['available' => true, 'items' => app(self::PLATFORM_INSIGHTS)->summary($actorUserId)];
    }

    private function operations(): array
    {
        $checks = array_values(array_filter($this->health->report()['checks'], fn ($c) => in_array($c['status'], ['warning', 'critical', 'unknown'], true)));

        return ['available' => true, 'items' => array_map(fn ($c) => ['label' => $c['label'], 'status' => $c['status'], 'summary' => $c['summary']], $checks)];
    }

    private function item(string $uid, string $title, string $detail): array
    {
        return ['uid' => $uid, 'title' => $title, 'detail' => $detail];
    }
}
