<?php

namespace App\Library\OwnerApp\Stats;

use App\Library\PlatformOwner\AccountDeletion\PermanentlyDeletedAccounts;
use App\Models\AiUsageLedgerEntry;
use App\Models\Business;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a dashboard figure is made of. Each list reads the same rows, with the same conditions and period, as the figure
 * in OwnerMetrics. At most 100 rows are returned; `total` and `count` always cover all of them.
 */
class OwnerRecords
{
    private const LIMIT = 100;

    /** @var array<int, Workspace|false> */
    private array $names = [];

    public function __construct(private readonly OwnerMetrics $metrics)
    {
    }

    public function list(string $metric, string $range, string $tz, ?string $from = null, ?string $to = null): ?array
    {
        [$start, $end] = $this->metrics->window($range, $tz, $from, $to);

        return match ($metric) {
            'mrr', 'arr', 'active_subscriptions' => $this->subscriptions(false),
            'past_due_mrr' => $this->subscriptions(true),
            'revenue' => $this->payments('paid', $start, $end),
            'failed_payments' => $this->payments('failed', $start, $end),
            'cancellations' => $this->result(PlatformSubscription::query()->whereBetween('canceled_at', [$start, $end])->orderByDesc('canceled_at')->get()
                ->map(fn ($s) => $this->row((int) $s->workspace_id, null, 'count', $s->canceled_at))),
            'new_registrations' => $this->result(User::query()->where('is_admin', false)->tap(fn ($q) => PermanentlyDeletedAccounts::withoutUsers($q))
                ->whereBetween('created_at', [$start, $end])->orderByDesc('id')->get()
                ->map(fn (User $u) => ['title' => trim($u->first_name . ' ' . $u->last_name) ?: $u->email, 'detail' => $u->email, 'value' => null, 'unit' => 'count',
                    'at' => $u->created_at?->toIso8601String(), 'account_uid' => Workspace::query()->where('owner_user_id', $u->id)->value('uid')])),
            'ai_cost' => $this->costs(AiUsageLedgerEntry::query()->whereBetween('created_at', [$start, $end])->whereNotNull('actual_cost_microusd')
                ->groupBy('workspace_id')->selectRaw('workspace_id, sum(actual_cost_microusd) as total')->toBase()->get()),
            'sms_cost' => $this->costs($this->byBusiness(DB::table('business_usage_ledger_entries as l')->join((new Business)->getTable() . ' as b', 'b.id', '=', 'l.business_id')
                ->whereBetween('l.created_at', [$start, $end])->whereIn('l.entry_type', ['usage_charge', 'usage_overage_charge'])
                ->where('l.meter_key', 'like', 'messaging_%')->whereNotNull('l.provider_cost_micro'), 'l.provider_cost_micro')),
            'call_cost' => $this->costs($this->byBusiness(DB::table('voice_call_costs as l')->leftJoin((new Business)->getTable() . ' as b', 'b.id', '=', 'l.business_id')
                ->where('l.payer', 'platform')->where('l.currency', 'USD')->whereBetween('l.occurred_at', [$start, $end]), 'l.cost_micro')),
            'other_provider_cost' => $this->costs($this->byBusiness(DB::table('seo_rank_provider_ledger as l')->leftJoin((new Business)->getTable() . ' as b', 'b.id', '=', 'l.business_id')
                ->whereBetween('l.created_at', [$start, $end])->whereNotNull('l.actual_micros'), 'l.actual_micros')),
            default => null,
        };
    }

    private function byBusiness($query, string $column): Collection
    {
        return $query->groupBy('b.workspace_id')->selectRaw('b.workspace_id as workspace_id, sum(' . $column . ') as total')->get();
    }

    private function subscriptions(bool $pastDueOnly): array
    {
        $rows = $this->metrics->payingSubscriptions()->when($pastDueOnly, fn ($q) => $q->where('status', 'past_due'))->get()
            ->map(function (PlatformSubscription $s) {
                $monthly = $this->metrics->monthlyMinor($s->price_snapshot, $s->billing_cycle_snapshot, (string) $s->currency_code);

                return $this->row((int) $s->workspace_id, $monthly === null ? null : (int) round($monthly), 'money_month', null,
                    str_replace('_', ' ', $s->status->value) . ($monthly === null ? ', no recorded price' : ''), strtoupper((string) $s->currency_code));
            });

        // The total is the dashboard's own, so rounding each row cannot make the two disagree by a cent.
        return ['totals' => $this->metrics->recurring()[$pastDueOnly ? 'past_due_mrr' : 'mrr']['value']] + $this->result($rows->sortByDesc('value')->values());
    }

    private function payments(string $outcome, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->result(DB::table('owner_platform_payments')->where('outcome', $outcome)->whereBetween('occurred_at', [$start, $end])
            ->orderByDesc('occurred_at')->get()
            ->map(fn ($p) => $this->row((int) $p->workspace_id, (int) $p->amount_minor, 'money', CarbonImmutable::parse($p->occurred_at, 'UTC'), null, $p->currency_code)));
    }

    /** @param Collection<int, object{workspace_id: ?int, total: mixed}> $sums */
    private function costs(Collection $sums): array
    {
        return $this->result($sums->sortByDesc('total')->values()->map(fn ($r) => $this->row((int) $r->workspace_id, (int) $r->total, 'microusd', null)));
    }

    private function row(int $workspaceId, ?int $value, string $unit, $at, ?string $detail = null, ?string $currency = null): array
    {
        $this->names[$workspaceId] ??= Workspace::query()->whereKey($workspaceId)->first(['uid', 'name']) ?? false;
        $w = $this->names[$workspaceId] ?: null;

        return ['title' => $w?->name ?? 'Deleted or platform account', 'detail' => $detail, 'value' => $value, 'unit' => $unit, 'currency' => $currency,
            'at' => $at?->toIso8601String(), 'account_uid' => $w?->uid];
    }

    private function result(Collection $rows): array
    {
        $totals = [];

        foreach ($rows as $row) {
            if ($row['value'] !== null) {
                $key = $row['currency'] ?? '';
                $totals[$key] = ($totals[$key] ?? 0) + $row['value'];
            }
        }

        return ['count' => $rows->count(), 'totals' => $totals, 'items' => $rows->take(self::LIMIT)->values()->all()];
    }
}
