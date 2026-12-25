<?php

namespace App\Library\OwnerApp\Stats;

use App\Enums\Business\BusinessStatus;
use App\Enums\Entitlement\WorkspacePlanAssignmentStatus;
use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\PlatformBilling\BillingCycle;
use App\Library\PlatformOwner\AccountDeletion\PermanentlyDeletedAccounts;
use App\Library\OwnerApp\Accounts\OwnerAccountDirectory;
use App\Models\AiUsageLedgerEntry;
use App\Models\Business;
use App\Models\BusinessUsageLedgerEntry;
use App\Models\BusinessVoiceCall;
use App\Models\MobileDevice;
use App\Models\PlatformSubscription;
use App\Models\PlatformSubscriptionEvent;
use App\Models\User;
use App\Models\WorkspacePlanAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The Owner dashboard numbers. Every metric is returned as
 * {value, previous, unit, note, available}: a figure that cannot be computed is `available: false` with a reason,
 * never zero. Money is per currency in minor units; currencies are never added together or converted.
 *
 * Definitions (also shown in the app):
 *  - MRR: each subscription in status active or past_due, not complimentary, at its agreed price, converted to one
 *    month: every-28-days price × (365.25 / 28) / 12, yearly ÷ 12, monthly as is. Trials are excluded. ARR = MRR × 12.
 *  - Revenue: subscription invoices actually paid (gross, before refunds and provider fees).
 *  - Churn: subscriptions cancelled in the range ÷ paying subscriptions that existed when it started.
 *  - Trial conversion: of subscriptions whose trial ended in the range, the share now active or past_due.
 */
class OwnerMetrics
{
    public const RANGES = ['today', 'week', 'month', '30d', '90d', 'year', 'custom'];

    private const PAYING = ['active', 'past_due'];

    public function overview(string $range, string $timezone, ?string $from = null, ?string $to = null): array
    {
        [$start, $end, $prevStart, $prevEnd] = $this->window($range, $timezone, $from, $to);

        return [
            'range' => ['key' => $range, 'from' => $start->toIso8601String(), 'to' => $end->toIso8601String(),
                'previous_from' => $prevStart->toIso8601String(), 'previous_to' => $prevEnd->toIso8601String(), 'timezone' => $timezone],
            'generated_at' => now()->toIso8601String(),
            'recurring' => $this->recurring(),
            'revenue' => [
                'today' => $this->revenueCard(...$this->window('today', $timezone)),
                'week' => $this->revenueCard(...$this->window('week', $timezone)),
                'month' => $this->revenueCard(...$this->window('month', $timezone)),
                'range' => $this->revenueCard($start, $end, $prevStart, $prevEnd),
            ],
            'accounts' => $this->accounts($start, $end, $prevStart, $prevEnd),
            'usage' => $this->usage($start, $end, $prevStart, $prevEnd),
            'profitability' => $this->profitability($start, $end),
            'series' => [
                'revenue' => $this->revenueSeries($start, $end, $timezone),
                'registrations' => $this->dailySeries($this->customers()->whereBetween('created_at', [$start, $end])->pluck('created_at'), $start, $end, $timezone),
                'ai_cost_microusd' => $this->costSeries($start, $end, $timezone),
            ],
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable, 3: CarbonImmutable} UTC */
    public function window(string $range, string $tz, ?string $from = null, ?string $to = null): array
    {
        $now = CarbonImmutable::now($tz);

        [$start, $end, $prevStart] = match ($range) {
            'today' => [$now->startOfDay(), $now, $now->subDay()->startOfDay()],
            'week' => [$now->startOfWeek(), $now, $now->subWeek()->startOfWeek()],
            'month' => [$now->startOfMonth(), $now, $now->subMonthNoOverflow()->startOfMonth()],
            '90d' => [$now->subDays(89)->startOfDay(), $now, $now->subDays(179)->startOfDay()],
            'year' => [$now->startOfYear(), $now, $now->subYear()->startOfYear()],
            'custom' => (function () use ($from, $to, $tz) {
                $a = CarbonImmutable::parse((string) $from, $tz)->startOfDay();
                $b = CarbonImmutable::parse((string) $to, $tz)->endOfDay();

                return [$a, $b, $a->subDays((int) $a->diffInDays($b) + 1)];
            })(),
            default => [$now->subDays(29)->startOfDay(), $now, $now->subDays(59)->startOfDay()],
        };

        // The comparison window is the same length as the current one, so a part-month is compared with a part-month.
        $prevEnd = $prevStart->addSeconds((int) $start->diffInSeconds($end));

        return [$start->utc(), $end->utc(), $prevStart->utc(), $prevEnd->utc()];
    }

    private function metric(mixed $value, mixed $previous = null, string $unit = 'count', ?string $note = null): array
    {
        return ['available' => $value !== null, 'value' => $value, 'previous' => $previous, 'unit' => $unit, 'note' => $note];
    }

    public function recurring(): array
    {
        $subs = $this->payingSubscriptions()->get(['status', 'price_snapshot', 'currency_code', 'billing_cycle_snapshot']);

        $mrr = [];
        $atRisk = [];
        $unpriced = 0;

        foreach ($subs as $sub) {
            $monthly = $this->monthlyMinor($sub->price_snapshot, $sub->billing_cycle_snapshot, (string) $sub->currency_code);

            if ($monthly === null) {
                $unpriced++;

                continue;
            }

            $currency = strtoupper((string) $sub->currency_code);
            $mrr[$currency] = ($mrr[$currency] ?? 0) + $monthly;

            if ($sub->status->value === 'past_due') {
                $atRisk[$currency] = ($atRisk[$currency] ?? 0) + $monthly;
            }
        }

        $round = fn (array $totals) => array_map(fn ($v) => (int) round($v), $totals);
        $note = $unpriced > 0 ? $unpriced . ' subscription(s) have no recorded price and are not included.' : null;

        return [
            'mrr' => $this->metric($round($mrr), null, 'money', $note),
            'arr' => $this->metric($round(array_map(fn ($v) => $v * 12, $mrr)), null, 'money', $note),
            'past_due_mrr' => $this->metric($round($atRisk), null, 'money'),
            'active_subscriptions' => $this->metric($subs->count()),
        ];
    }

    /** The subscriptions MRR is made of: the figure and its drill-down read the same rows. */
    public function payingSubscriptions(): \Illuminate\Database\Eloquent\Builder
    {
        $complimentary = WorkspacePlanAssignment::query()->where('is_complimentary', true)->pluck('workspace_id')->all();

        return PlatformSubscription::query()->whereIn('status', self::PAYING)->whereNotIn('workspace_id', $complimentary)
            ->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'platform_subscriptions.workspace_id'));
    }

    public function monthlyMinor(?string $price, ?string $cycle, string $currency): ?float
    {
        if ($price === null || strlen($currency) !== 3) {
            return null;
        }

        $factor = match (mb_strtolower(trim((string) $cycle))) {
            BillingCycle::EVERY_28_DAYS => (365.25 / BillingCycle::PERIOD_DAYS) / 12,
            BillingCycle::YEARLY => 1 / 12,
            BillingCycle::MONTHLY => 1,
            default => null,
        };

        return $factor === null ? null : (float) $price * $this->minorPerUnit($currency) * $factor;
    }

    private function minorPerUnit(string $currency): int
    {
        return in_array(strtoupper($currency), ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true) ? 1 : 100;
    }

    /** When the platform first recorded a billing webhook; before that, absence of payments means "unknown". */
    private function revenueCoverage(): ?CarbonImmutable
    {
        $first = PlatformSubscriptionEvent::query()->min('created_at');

        return $first === null ? null : CarbonImmutable::parse($first);
    }

    private function revenue(CarbonImmutable $start, CarbonImmutable $end): ?array
    {
        $coverage = $this->revenueCoverage();

        if ($coverage === null || $end->lt($coverage)) {
            return null;
        }

        return DB::table('owner_platform_payments')->where('outcome', 'paid')->whereBetween('occurred_at', [$start, $end])
            ->selectRaw('currency_code, sum(amount_minor) as total')->groupBy('currency_code')->pluck('total', 'currency_code')
            ->map(fn ($v) => (int) $v)->all();
    }

    private function revenueCard(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $prevStart, CarbonImmutable $prevEnd): array
    {
        $coverage = $this->revenueCoverage();
        $current = $this->revenue($start, $end);
        $note = $current === null
            ? 'No Stripe billing events are recorded for this period.'
            : ($start->lt($coverage) ? 'Billing records begin ' . $coverage->toDateString() . '; earlier days are missing.' : null);

        return $this->metric($current, $this->revenue($prevStart, $prevEnd), 'money', $note);
    }

    private function customers()
    {
        return User::query()->where('is_admin', false)->tap(fn ($q) => PermanentlyDeletedAccounts::withoutUsers($q));
    }

    private function accounts(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $prevStart, CarbonImmutable $prevEnd): array
    {
        $trials = fn () => WorkspacePlanAssignment::query()->where('status', WorkspacePlanAssignmentStatus::Active->value)
            ->where('is_complimentary', false)->whereNull('grace_started_at')->whereNull('locked_at');

        $registrations = fn ($a, $b) => $this->customers()->whereBetween('created_at', [$a, $b])->count();
        $cancelled = fn ($a, $b) => PlatformSubscription::query()->whereBetween('canceled_at', [$a, $b])->count();
        $failed = function ($a, $b) {
            $coverage = $this->revenueCoverage();

            return $coverage === null || $b->lt($coverage) ? null
                : DB::table('owner_platform_payments')->where('outcome', 'failed')->whereBetween('occurred_at', [$a, $b])->count();
        };
        $churn = function ($a, $b) use ($cancelled): ?float {
            $base = PlatformSubscription::query()->whereNotNull('provider_subscription_id')->where('created_at', '<', $a)
                ->where(fn ($q) => $q->whereNull('canceled_at')->orWhere('canceled_at', '>=', $a))->count();

            return $base === 0 ? null : round($cancelled($a, $b) / $base * 100, 1);
        };
        $conversion = function ($a, $b): ?float {
            $ended = PlatformSubscription::query()->whereBetween('trial_ends_at', [$a, $b->min(CarbonImmutable::now())]);
            $total = (clone $ended)->count();

            return $total === 0 ? null : round((clone $ended)->whereIn('status', self::PAYING)->count() / $total * 100, 1);
        };
        $activeUsers = fn ($a) => $this->customers()->where(fn ($w) => $w->where('last_access_at', '>=', $a)
            ->orWhereIn('users.id', MobileDevice::query()->select('user_id')->where('last_seen_at', '>=', $a)))->count();

        return [
            'trial_accounts' => $this->metric($trials()->where('trial_ends_at', '>', now())->count()),
            'expiring_trials' => $this->metric($trials()->whereBetween('trial_ends_at', [now(), now()->addDays(7)])->count(), null, 'count', 'Next 7 days'),
            'new_registrations' => $this->metric($registrations($start, $end), $registrations($prevStart, $prevEnd)),
            'conversion_rate' => $this->metric($conversion($start, $end), $conversion($prevStart, $prevEnd), 'percent', 'No trial ended in this range.'),
            'cancellations' => $this->metric($cancelled($start, $end), $cancelled($prevStart, $prevEnd), 'count', 'A resubscribed account is counted once.'),
            'failed_payments' => $this->metric($failed($start, $end), $failed($prevStart, $prevEnd), 'count',
                $failed($start, $end) === null ? 'No Stripe billing events are recorded for this period.' : null),
            'churn_rate' => $this->metric($churn($start, $end), $churn($prevStart, $prevEnd), 'percent', 'Needs subscriptions older than the range.'),
            'active_businesses' => $this->metric(Business::query()->where('status', BusinessStatus::Active->value)
                ->tap(fn ($q) => PermanentlyDeletedAccounts::withoutBusinesses($q, 'businesses.id'))->count()),
            'active_users' => $this->metric($activeUsers($start), null, 'count', 'Signed in on the web or used the mobile app since the range began.'),
            'inactive_accounts' => $this->metric(app(OwnerAccountDirectory::class)->inactiveCount(), null, 'count', 'No sign-in or app use for 14 days.'),
            'agency_accounts' => $this->metric(WorkspacePlanAssignment::query()
                ->whereHas('catalog', fn ($c) => $c->where('tier', WorkspacePlanTier::Agency->value))->count()),
        ];
    }

    private function usage(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $prevStart, CarbonImmutable $prevEnd): array
    {
        $ai = fn ($a, $b) => AiUsageLedgerEntry::query()->whereBetween('created_at', [$a, $b])->whereNotNull('actual_cost_microusd');
        $sms = function ($a, $b): array {
            $rows = BusinessUsageLedgerEntry::query()->whereBetween('created_at', [$a, $b])
                ->whereIn('entry_type', ['usage_charge', 'usage_overage_charge'])->where('meter_key', 'like', 'messaging_%');
            $total = (clone $rows)->count();
            $priced = (clone $rows)->whereNotNull('provider_cost_micro')->count();

            return [
                'cost' => $priced === 0 && $total > 0 ? null : (int) (clone $rows)->sum('provider_cost_micro'),
                'note' => $priced < $total ? ($total - $priced) . ' of ' . $total . ' charges have no provider cost recorded.' : null,
            ];
        };
        $current = $sms($start, $end);
        $calls = BusinessVoiceCall::query()->whereBetween('created_at', [$start, $end]);

        return [
            'ai_cost' => $this->metric((int) $ai($start, $end)->sum('actual_cost_microusd'), (int) $ai($prevStart, $prevEnd)->sum('actual_cost_microusd'), 'microusd', 'Settled platform AI cost.'),
            'ai_requests' => $this->metric($ai($start, $end)->count(), $ai($prevStart, $prevEnd)->count()),
            'sms_cost' => $this->metric($current['cost'], $sms($prevStart, $prevEnd)['cost'], 'microusd', $current['note'] ?? 'Provider cost of metered messages.'),
            'call_count' => $this->metric((clone $calls)->count()),
            'call_minutes' => $this->metric((int) ceil((int) (clone $calls)->sum('duration_seconds') / 60)),
            'call_cost' => $this->metric($this->voiceCost($start, $end), $this->voiceCost($prevStart, $prevEnd), 'microusd', $this->voiceCostNote($start, $end)),
            'other_provider_cost' => $this->metric($this->seoCost($start, $end), $this->seoCost($prevStart, $prevEnd), 'microusd', 'SEO rank-check data.'),
            'number_rental_monthly' => $this->metric($this->numberRental(), null, 'microusd', 'Current monthly carrier rental of active numbers, where recorded. Not part of the period margin.'),
        ];
    }

    private function profitability(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $revenue = $this->revenue($start, $end);
        $usd = $revenue['USD'] ?? null;
        $otherCurrencies = array_diff(array_keys($revenue ?? []), ['USD']);

        if ($usd === null || $otherCurrencies !== []) {
            return ['gross_margin' => $this->metric(null, null, 'money', $usd === null
                ? 'Needs collected USD revenue in this range.' : 'Revenue is in several currencies; no conversion rates are recorded.')];
        }

        $ai = (int) AiUsageLedgerEntry::query()->whereBetween('created_at', [$start, $end])->sum('actual_cost_microusd');
        $sms = (int) BusinessUsageLedgerEntry::query()->whereBetween('created_at', [$start, $end])
            ->whereIn('entry_type', ['usage_charge', 'usage_overage_charge'])->where('meter_key', 'like', 'messaging_%')->sum('provider_cost_micro');
        $voice = $this->voiceCost($start, $end);
        $expenses = $ai + $sms + ($voice ?? 0) + (int) $this->seoCost($start, $end);

        return ['gross_margin' => $this->metric(['USD' => $usd - (int) round($expenses / 10000)], null, 'money',
            'Estimate: subscription revenue minus recorded AI, SMS, ' . ($voice === null ? '' : 'voice, ') . 'and SEO data cost. '
            . ($voice === null ? 'Voice cost is not included (none recorded). ' : '')
            . 'Excludes payment fees, number rental and hosting.')];
    }

    /** Platform-paid call cost in USD micros, or null when the carrier has reported none. An agency's own account is its own expense. */
    private function voiceCost(CarbonImmutable $start, CarbonImmutable $end): ?int
    {
        $rows = DB::table('voice_call_costs')->where('payer', 'platform')->where('currency', 'USD')->whereBetween('occurred_at', [$start, $end]);

        return (clone $rows)->exists() ? (int) $rows->sum('cost_micro') : null;
    }

    private function voiceCostNote(CarbonImmutable $start, CarbonImmutable $end): string
    {
        $calls = BusinessVoiceCall::query()->whereNull('agency_prospecting_channel_id')->whereNotNull('telnyx_call_control_id')->whereBetween('created_at', [$start, $end]);
        $total = (clone $calls)->count();
        $priced = (clone $calls)->whereIn('id', DB::table('voice_call_costs')->whereNotNull('business_voice_call_id')->select('business_voice_call_id'))->count();

        if ($this->voiceCost($start, $end) === null) {
            return 'No carrier cost recorded. Enable call cost webhooks on the Telnyx connection; earlier calls cannot be filled in.';
        }

        return 'Carrier-reported cost.' . ($priced < $total ? ' ' . ($total - $priced) . ' of ' . $total . ' calls have none recorded.' : '');
    }

    private function seoCost(CarbonImmutable $start, CarbonImmutable $end): int
    {
        return (int) DB::table('seo_rank_provider_ledger')->whereBetween('created_at', [$start, $end])->whereNotNull('actual_micros')->sum('actual_micros');
    }

    /** Null when no active number has a recorded rental. */
    private function numberRental(): ?int
    {
        $rows = DB::table('business_messaging_numbers')->whereNull('released_at')->whereNotNull('monthly_cost_micro')->where('cost_currency', 'USD');

        return (clone $rows)->exists() ? (int) $rows->sum('monthly_cost_micro') : null;
    }

    private function revenueSeries(CarbonImmutable $start, CarbonImmutable $end, string $tz): array
    {
        $rows = DB::table('owner_platform_payments')->where('outcome', 'paid')->whereBetween('occurred_at', [$start, $end])->get(['occurred_at', 'amount_minor', 'currency_code']);

        return $rows->groupBy('currency_code')->map(function ($group) use ($start, $end, $tz) {
            $sums = [];

            foreach ($group as $row) {
                $day = CarbonImmutable::parse($row->occurred_at, 'UTC')->setTimezone($tz)->toDateString();
                $sums[$day] = ($sums[$day] ?? 0) + (int) $row->amount_minor;
            }

            return $this->fill($sums, $start, $end, $tz);
        })->all();
    }

    private function costSeries(CarbonImmutable $start, CarbonImmutable $end, string $tz): array
    {
        $sums = [];

        foreach (AiUsageLedgerEntry::query()->whereBetween('created_at', [$start, $end])->whereNotNull('actual_cost_microusd')->cursor() as $row) {
            $day = CarbonImmutable::parse($row->created_at)->setTimezone($tz)->toDateString();
            $sums[$day] = ($sums[$day] ?? 0) + (int) $row->actual_cost_microusd;
        }

        return $this->fill($sums, $start, $end, $tz);
    }

    private function dailySeries($times, CarbonImmutable $start, CarbonImmutable $end, string $tz): array
    {
        $sums = [];

        foreach ($times as $time) {
            $day = CarbonImmutable::parse($time)->setTimezone($tz)->toDateString();
            $sums[$day] = ($sums[$day] ?? 0) + 1;
        }

        return $this->fill($sums, $start, $end, $tz);
    }

    private function fill(array $sums, CarbonImmutable $start, CarbonImmutable $end, string $tz): array
    {
        $points = [];
        $day = $start->setTimezone($tz)->startOfDay();
        $last = $end->setTimezone($tz)->startOfDay();

        while ($day->lte($last) && count($points) < 400) {
            $points[] = ['date' => $day->toDateString(), 'value' => $sums[$day->toDateString()] ?? 0];
            $day = $day->addDay();
        }

        return $points;
    }
}
