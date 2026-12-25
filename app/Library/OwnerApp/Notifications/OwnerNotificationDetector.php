<?php

namespace App\Library\OwnerApp\Notifications;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\Entitlement\WorkspacePlanAssignmentStatus;
use App\Library\OwnerApp\Health\OwnerHealth;
use App\Library\PlatformOwner\AccountDeletion\PermanentlyDeletedAccounts;
use App\Models\AiUsageLedgerEntry;
use App\Models\BusinessGoogleConnection;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Models\WebsiteDomain;
use App\Models\Workspace;
use App\Models\WorkspacePlanAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the platform's own records and writes one notification per occurrence. Nothing is hooked into customer
 * flows and no provider is called, so detection can never slow or break a sign-up or a payment. Only the last two
 * days are considered, so switching this on does not replay history.
 */
class OwnerNotificationDetector
{
    private const WINDOW_HOURS = 48;

    private const LIMIT = 100;

    public function __construct(private readonly OwnerNotificationSettings $settings, private readonly OwnerHealth $health)
    {
    }

    /** @return int new notifications */
    public function run(): int
    {
        $added = 0;
        $since = now()->subHours(self::WINDOW_HOURS);
        $s = $this->settings->get();

        foreach (['registrations', 'subscriptions', 'payments', 'trials', 'integrations', 'websites', 'certificates', 'platform', 'spending'] as $source) {
            try {
                $added += $this->{$source}($since, $s);
            } catch (Throwable $e) {
                // One source that cannot be read must not silence the others.
                report($e);
            }
        }

        return $added;
    }

    private function record(string $type, string $key, string $title, ?string $detail = null, $at = null, ?string $accountUid = null): int
    {
        return DB::table('owner_notifications')->insertOrIgnore([
            'uid' => (string) Str::uuid(), 'type' => $type, 'dedupe_key' => mb_substr($type . ':' . $key, 0, 191),
            'title' => mb_substr($title, 0, 160), 'detail' => $detail === null ? null : mb_substr($detail, 0, 255),
            'account_uid' => $accountUid, 'occurred_at' => $at ?? now(),
            'push_status' => $this->settings->get()['types'][$type] ? 'pending' : 'off',
        ]);
    }

    private function registrations($since): int
    {
        $users = User::query()->where('is_admin', false)->where('created_at', '>=', $since)
            ->tap(fn ($q) => PermanentlyDeletedAccounts::withoutUsers($q))->orderBy('id')->limit(self::LIMIT)->get();

        return $users->sum(fn (User $u) => $this->record('registration', (string) $u->uid,
            'New sign-up: ' . (trim($u->first_name . ' ' . $u->last_name) ?: 'unnamed'), null, $u->created_at));
    }

    private function subscriptions($since): int
    {
        $added = 0;

        // Paying for the first time: the first money collected from this account.
        $first = DB::table('owner_platform_payments')->where('outcome', 'paid')->where('amount_minor', '>', 0)->whereNotNull('workspace_id')
            ->groupBy('workspace_id')->havingRaw('min(occurred_at) >= ?', [$since])->selectRaw('workspace_id, min(occurred_at) as at')->limit(self::LIMIT)->get();

        foreach ($first as $row) {
            $added += $this->forAccount('paid_subscription', (string) $row->workspace_id, (int) $row->workspace_id, 'First payment from %s', null, $row->at);
        }

        foreach (PlatformSubscription::query()->where('canceled_at', '>=', $since)->limit(self::LIMIT)->get() as $sub) {
            $added += $this->forAccount('cancellation', $sub->id . ':' . $sub->canceled_at->timestamp, (int) $sub->workspace_id,
                '%s cancelled their subscription', null, $sub->canceled_at);
        }

        return $added;
    }

    private function payments($since): int
    {
        $added = 0;

        foreach (DB::table('owner_platform_payments')->where('outcome', 'failed')->where('occurred_at', '>=', $since)->limit(self::LIMIT)->get() as $row) {
            $added += $this->forAccount('payment_failed', (string) $row->provider_invoice_id, (int) $row->workspace_id, 'Payment failed for %s',
                number_format($row->amount_minor / 100, 2) . ' ' . $row->currency_code, $row->occurred_at);
        }

        return $added;
    }

    private function trials($since, array $s): int
    {
        $added = 0;
        $trials = WorkspacePlanAssignment::query()->where('status', WorkspacePlanAssignmentStatus::Active->value)
            ->where('is_complimentary', false)->whereNull('locked_at')
            ->whereBetween('trial_ends_at', [$since, now()->addDays($s['trial_days'])])->limit(self::LIMIT)->get();

        foreach ($trials as $trial) {
            $ended = $trial->trial_ends_at->isPast();
            $added += $this->forAccount('trial_ending', $trial->workspace_id . ':' . $trial->trial_ends_at->toDateString() . ($ended ? ':ended' : ''),
                (int) $trial->workspace_id, $ended ? '%s\'s trial ended' : '%s\'s trial ends soon',
                'Ends ' . $trial->trial_ends_at->format('M j, Y'), $ended ? $trial->trial_ends_at : now());
        }

        return $added;
    }

    private function integrations($since): int
    {
        $added = 0;

        foreach (BusinessGoogleConnection::query()->whereIn('product', array_column(GoogleConnectionProduct::cases(), 'value'))
            ->whereNotNull('failure_classification')->where('updated_at', '>=', $since)->with('business.workspace')->limit(self::LIMIT)->get() as $c) {
            $reason = $c->failure_classification instanceof \BackedEnum ? $c->failure_classification->value : (string) $c->failure_classification;
            // Once per connection and failure per day.
            $added += $this->record('integration', 'google:' . $c->id . ':' . $reason . ':' . now()->toDateString(),
                'Google connection failed: ' . ($c->business?->name ?? 'Business'), str_replace('_', ' ', $reason), $c->updated_at, $c->business?->workspace?->uid);
        }

        return $added;
    }

    private function websites(): int
    {
        return DB::table('owner_uptime_checks as u')->join((new WebsiteDomain)->getTable() . ' as d', 'd.id', '=', 'u.website_domain_id')
            ->whereNotNull('u.down_since')->limit(self::LIMIT)->get(['d.domain', 'u.website_domain_id', 'u.down_since'])
            ->sum(fn ($r) => $this->record('website_down', $r->website_domain_id . ':' . strtotime((string) $r->down_since),
                $r->domain . ' is not responding', null, $r->down_since));
    }

    private function certificates($since, array $s): int
    {
        if (! config('owner.ssl_probe_enabled')) {
            return 0;
        }

        return DB::table('owner_domain_certificates as c')->join((new WebsiteDomain)->getTable() . ' as d', 'd.id', '=', 'c.website_domain_id')
            ->whereNotNull('c.expires_at')->where('c.expires_at', '<=', now()->addDays($s['ssl_days']))->limit(self::LIMIT)
            ->get(['d.domain', 'c.website_domain_id', 'c.expires_at'])
            ->sum(fn ($r) => $this->record('ssl_expiry', $r->website_domain_id . ':' . substr((string) $r->expires_at, 0, 10),
                'Certificate for ' . $r->domain . (CarbonImmutable::parse($r->expires_at)->isPast() ? ' has expired' : ' expires soon'),
                'Expires ' . CarbonImmutable::parse($r->expires_at)->format('M j, Y')));
    }

    /** The critical health checks. A stopped scheduler cannot report itself: the app's Health tab shows that. */
    private function platform(): int
    {
        return collect($this->health->report()['checks'])->where('status', 'critical')->reject(fn ($c) => in_array($c['key'], ['scheduler', 'ssl'], true))
            ->sum(fn ($c) => $this->record('platform_failure', $c['key'] . ':' . now()->toDateString(), $c['label'] . ' needs attention', $c['summary']));
    }

    private function spending($since, array $s): int
    {
        $cost = fn ($a, $b) => (int) AiUsageLedgerEntry::query()->where('created_at', '>=', $a)->where('created_at', '<', $b)->sum('actual_cost_microusd');
        $today = $cost(now()->subDay(), now()->addMinute());
        $average = $cost(now()->subDays(15), now()->subDay()) / 14;

        if ($today <= $s['spend_floor_usd'] * 1e6 || $today <= $average * (float) config('owner.spend_spike_multiple')) {
            return 0;
        }

        return $this->record('spending', 'ai:' . now()->toDateString(), 'AI spending is unusually high',
            sprintf('Last 24h $%.2f, 14-day daily average $%.2f', $today / 1e6, $average / 1e6));
    }

    /** @param string $title with one %s for the account's name */
    private function forAccount(string $type, string $key, int $workspaceId, string $title, ?string $detail, $at): int
    {
        $workspace = Workspace::query()->whereKey($workspaceId)
            ->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'workspaces.id'))->first();

        return $workspace === null ? 0 : $this->record($type, $key, sprintf($title, $workspace->name), $detail, $at, $workspace->uid);
    }
}
