<?php

namespace App\Library\AgencySeo;

use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\AgencySeoClientSetting;
use App\Models\AgencySeoSnapshot;
use App\Models\AgencySeoTask;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read model for the agency screens. Everything comes from cached client facts, daily snapshots and the task and ledger
 * tables, in a fixed number of queries however many clients there are; a figure nobody measured stays null.
 */
final class AgencyView
{
    public function __construct(private readonly AgencySeoBoard $board, private readonly AgencySeoContext $context) {}

    /** @return Collection<int, array<string, mixed>> one row per managed client, keyed by business id */
    public function clients(Workspace $agency, int $days = 30): Collection
    {
        $businesses = collect($this->board->businesses($agency))->keyBy('id');
        $ids = $businesses->keys()->all();
        $agencyId = (int) $agency->id;
        if ($ids === []) {
            return collect();
        }

        $settings = AgencySeoClientSetting::query()->where('agency_workspace_id', $agencyId)->whereIn('business_id', $ids)->get()->keyBy('business_id');
        $snapshots = AgencySeoSnapshot::query()->where('agency_workspace_id', $agencyId)->whereIn('business_id', $ids)
            ->where('captured_on', '>=', now()->subDays($days * 2)->toDateString())->orderBy('captured_on')->get()->groupBy('business_id');
        $tasks = AgencySeoTask::query()->where('agency_workspace_id', $agencyId)->whereIn('business_id', $ids)
            ->whereIn('status', [TaskStatus::AwaitingApproval->value, TaskStatus::Blocked->value, TaskStatus::Failed->value])
            ->get(['id', 'business_id', 'status', 'priority', 'title'])->groupBy('business_id');
        $paused = $this->context->settings($agencyId);
        $cutoff = now()->subDays($days)->toDateString();

        return $businesses->map(function ($business) use ($settings, $snapshots, $tasks, $paused, $cutoff) {
            $client = $settings->get($business->id);
            $series = $snapshots->get($business->id, collect());
            $latest = $series->last();
            // The comparison point is the newest snapshot at or before the start of the range.
            $before = $series->filter(fn ($s) => $s->captured_on->toDateString() <= $cutoff)->last();
            $open = $tasks->get($business->id, collect());
            $facts = $client?->facts;
            $failed = $open->where('status', TaskStatus::Failed)->count();
            $urgent = $open->whereIn('priority', ['critical', 'high'])->count();
            $next = $open->sortBy(fn ($t) => [array_search($t->priority, ['critical', 'high', 'normal', 'low'], true), $t->id])->first();
            $automation = $paused->paused_at !== null || ! $paused->automation_enabled ? 'Paused (agency)'
                : ($client?->paused_at !== null ? 'Paused' : ($client?->onboarded_at === null ? 'Waiting for first audit' : 'On'));

            return [
                'business' => $business,
                'facts' => $facts,
                'website' => $facts['website']['type'] ?? null,
                'health' => $latest?->health_score,
                'health_change' => $latest && $before && $latest->health_score !== null && $before->health_score !== null ? $latest->health_score - $before->health_score : null,
                'position' => $latest?->avg_map_position,
                // Positive = moved up the map (a smaller number is better).
                'position_change' => $latest?->avg_map_position !== null && $before?->avg_map_position !== null ? round($before->avg_map_position - $latest->avg_map_position, 1) : null,
                'top3' => (int) ($latest?->top3_keywords ?? 0),
                'tracked' => (int) ($latest?->tracked_keywords ?? 0),
                'requests' => (int) ($latest?->review_requests_30d ?? 0),
                'visits' => $latest?->organic_visits_30d,
                'visits_before' => $before?->organic_visits_30d,
                'enquiries' => $latest?->organic_enquiries_30d,
                'enquiries_before' => $before?->organic_enquiries_30d,
                'google' => $facts === null ? '—' : (! $facts['google']['connected'] ? 'Not connected' : (! $facts['google']['verified'] ? 'Not verified' : 'Connected')),
                'automation' => $automation,
                'audited' => $client?->last_audited_at,
                'error' => $client?->last_error,
                'pending' => $open->where('status', TaskStatus::AwaitingApproval)->count(),
                'manual' => $open->where('status', TaskStatus::Blocked)->count(),
                'failed' => $failed,
                'attention' => $failed * 100 + $urgent * 10 + ($client?->last_error ? 50 : 0),
                'next' => $next?->title,
            ];
        })->sortByDesc('attention');
    }

    /** @return array<string, array{value: int|float|string|null, note: ?string}> */
    public function kpis(Workspace $agency, Collection $clients, int $days): array
    {
        $agencyId = (int) $agency->id;
        $since = now()->subDays($days);
        $ids = $clients->keys()->all() ?: [0];
        $sum = fn (string $key) => $clients->pluck($key)->filter(fn ($v) => $v !== null);
        $delta = function (string $key) use ($clients): ?string {
            $both = $clients->filter(fn ($c) => $c[$key] !== null && $c[$key.'_before'] !== null);
            if ($both->isEmpty()) {
                return null;
            }
            $d = $both->sum($key) - $both->sum($key.'_before');

            return ($d >= 0 ? '+' : '').$d.' vs before';
        };
        $tracked = $clients->sum('tracked');
        $visits = $sum('visits');
        $enquiries = $sum('enquiries');
        $spend = AgencyBudget::spend($agencyId);
        $done = AgencySeoTask::query()->where('agency_workspace_id', $agencyId)->whereIn('business_id', $ids)
            ->whereIn('status', [TaskStatus::Completed->value, TaskStatus::Verified->value])->where('executed_at', '>=', $since)->count();

        return [
            'Managed clients' => ['value' => $clients->count(), 'note' => null],
            'Active automations' => ['value' => $clients->where('automation', 'On')->count(), 'note' => null],
            'Completed actions' => ['value' => $done, 'note' => 'last '.$days.' days'],
            'Waiting for approval' => ['value' => $clients->sum('pending'), 'note' => null],
            'Need attention' => ['value' => $clients->where('attention', '>', 0)->count(), 'note' => null],
            'Ranking improvements' => ['value' => $clients->where('position_change', '>', 0)->count(), 'note' => 'clients up on the map'],
            'Top-3 searches' => ['value' => $clients->sum('top3'), 'note' => 'of '.$tracked.' tracked'],
            'Local visibility' => ['value' => $tracked === 0 ? null : round(100 * $clients->sum('top3') / $tracked).'%', 'note' => 'tracked searches in top 3'],
            'Review requests' => ['value' => $clients->sum('requests'), 'note' => 'last 30 days'],
            'Organic visits' => ['value' => $visits->isEmpty() ? null : $visits->sum(), 'note' => $delta('visits') ?? 'measured, last 30 days'],
            'Organic enquiries' => ['value' => $enquiries->isEmpty() ? null : $enquiries->sum(), 'note' => $delta('enquiries') ?? 'measured, last 30 days'],
            'Provider spend' => ['value' => AgencyBudget::money($spend['total']), 'note' => 'this month'],
        ];
    }

    /** @return array<string, list<array{date: string, value: float}>> one series per metric, from daily snapshots */
    public function trends(Workspace $agency, Collection $clients, int $days): array
    {
        $rows = DB::table('agency_seo_snapshots')->where('agency_workspace_id', $agency->id)->whereIn('business_id', $clients->keys()->all() ?: [0])
            ->where('captured_on', '>=', Carbon::now()->subDays($days)->toDateString())->groupBy('captured_on')->orderBy('captured_on')
            ->selectRaw('captured_on, avg(health_score) as health, sum(top3_keywords) as top3, avg(avg_map_position) as position, sum(organic_visits_30d) as visits, sum(organic_enquiries_30d) as enquiries')->get();
        $out = [];
        foreach (['health' => 'health', 'top3' => 'top3', 'position' => 'position', 'visits' => 'visits', 'enquiries' => 'enquiries'] as $key => $column) {
            $out[$key] = $rows->filter(fn ($r) => $r->{$column} !== null)
                ->map(fn ($r) => ['date' => (string) $r->captured_on, 'value' => round((float) $r->{$column}, 1)])->values()->all();
        }

        return $out;
    }
}
