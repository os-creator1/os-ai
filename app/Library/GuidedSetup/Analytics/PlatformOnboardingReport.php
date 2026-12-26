<?php

namespace App\Library\GuidedSetup\Analytics;

use App\Library\GuidedSetup\Configure\StepResult;
use App\Library\PlatformOwner\PlatformOwnerAuthority;
use App\Models\Business;
use App\Models\GuidedSetupSession;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The platform owner's view of guided setup, for the private Owner App (PR #895). Read-only: it only selects.
 * Contract: docs/onboarding/OWNER-REPORTING-CONTRACT.md.
 */
final class PlatformOnboardingReport
{
    private const STALLED_DAYS = 3;

    public function __construct(
        private readonly PlatformOwnerAuthority $authority,
        private readonly SetupProgress $progress,
    ) {
    }

    /**
     * Setups started in the window.
     *
     * @return array<string, mixed>
     *
     * @throws AuthorizationException when the actor is not a platform administrator
     */
    public function report(int $actorUserId, ?Carbon $from = null, ?Carbon $to = null, int $helpLimit = 50): array
    {
        $this->authority->assertAdministrator($actorUserId);

        $from ??= now()->subDays(90);
        $to ??= now();

        // An agency's unclaimed draft is preparation, not a business going through setup.
        $sessions = GuidedSetupSession::query()
            ->whereBetween('started_at', [$from, $to])
            ->where(fn ($q) => $q->whereNull('agency_workspace_id')->orWhereNotNull('business_id'))
            ->orderBy('id')->limit(5000)->get();
        $done = $sessions->whereNotNull('configured_at');
        $minutes = $done->map(fn ($s) => $s->started_at->diffInSeconds($s->configured_at) / 60);
        $drop = [];

        foreach ($sessions->whereNull('configured_at')->filter(fn ($s) => $this->stalled($s)) as $session) {
            $last = collect($this->progress->milestones($session))->filter()->keys()->last();
            $drop[$last] = ($drop[$last] ?? 0) + 1;
        }

        arsort($drop);
        $failedSources = DB::table('guided_setup_sources')->whereIn('session_id', $sessions->pluck('id'))->where('status', 'failed')
            ->selectRaw('type, error_code, count(*) as total')->groupBy('type', 'error_code')->orderByDesc('total')->get();
        $firstAction = $done->whereNotNull('first_action_at')->map(fn ($s) => $s->configured_at->diffInSeconds($s->first_action_at, false) / 3600);

        return [
            'window' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'started' => $sessions->count(),
            'completed' => $done->count(),
            'activated' => $sessions->whereNotNull('activated_at')->count(),
            // Null, never zero, when there is nothing to divide.
            'completion_rate' => $sessions->isEmpty() ? null : round($done->count() / $sessions->count(), 4),
            'average_minutes' => $minutes->isEmpty() ? null : round($minutes->avg(), 1),
            'median_minutes' => $minutes->isEmpty() ? null : round($minutes->median(), 1),
            'drop_off' => collect($drop)->map(fn ($n, $key) => ['after' => $key, 'label' => SetupProgress::MILESTONES[$key], 'sessions' => $n])->values()->all(),
            'missing_integrations' => $this->missingIntegrations($done),
            'failed_extraction' => [
                'total' => (int) $failedSources->sum('total'),
                'by_reason' => $failedSources->map(fn ($r) => ['source' => $r->type, 'reason' => $r->error_code, 'total' => (int) $r->total])->all(),
            ],
            'needs_help' => $this->needsHelp($sessions, $helpLimit),
            'first_action' => [
                'businesses' => $firstAction->count(),
                'median_hours_after_build' => $firstAction->isEmpty() ? null : round(max(0, $firstAction->median()), 1),
            ],
        ];
    }

    private function stalled(GuidedSetupSession $session): bool
    {
        return $session->status !== GuidedSetupSession::ACTIVATED && $session->last_activity_at?->lt(now()->subDays(self::STALLED_DAYS)) === true;
    }

    /**
     * Built businesses that don't have each service connected, from the connection rows themselves.
     *
     * @return array{businesses: int, missing: array<string, int>}
     */
    private function missingIntegrations(Collection $done): array
    {
        $ids = $done->pluck('business_id')->filter()->unique()->values();
        $with = fn (string $table, string $column, mixed $value) => DB::table($table)->whereIn('business_id', $ids)->where($column, $value)->distinct()->pluck('business_id')->count();
        $connected = [
            'email' => $with('business_email_accounts', 'state', 'active'),
            'google_profile' => DB::table('business_google_connections')->whereIn('business_id', $ids)->where('product', 'business_profile')->where('state', 'active')->distinct()->pluck('business_id')->count(),
            'payments' => $with('business_stripe_connections', 'status', 'active'),
            'phone' => DB::table('business_messaging_numbers as n')->join('business_messaging_identities as i', 'i.id', '=', 'n.business_messaging_identity_id')
                ->whereIn('i.business_id', $ids)->where('n.status', 'active')->distinct()->pluck('i.business_id')->count(),
        ];

        return ['businesses' => $ids->count(), 'missing' => array_map(fn (int $n) => $ids->count() - $n, $connected)];
    }

    /** @return list<array{business_id: ?int, business: ?string, owner_user_id: int, reasons: list<string>, last_activity_at: ?string}> */
    private function needsHelp(Collection $sessions, int $limit): array
    {
        $failed = DB::table('guided_setup_sources')->whereIn('session_id', $sessions->pluck('id'))->where('status', 'failed')->distinct()->pluck('session_id')->flip();
        $rows = $sessions->map(function (GuidedSetupSession $s) use ($failed) {
            $reasons = array_values(array_filter([
                collect($s->results ?? [])->contains(fn ($r) => $r['status'] === StepResult::FAILED) ? 'part_of_setup_failed' : null,
                $failed->has($s->id) && $s->configured_at === null ? 'could_not_read_what_they_shared' : null,
                $s->configured_at === null && $this->stalled($s) ? 'stopped_before_building' : null,
            ]));

            return $reasons === [] ? null : [$s, $reasons];
        })->filter()->sortByDesc(fn ($row) => count($row[1]))->take(max(1, min(200, $limit)));
        $names = Business::query()->whereIn('id', $rows->map(fn ($r) => $r[0]->business_id)->filter())->pluck('name', 'id');

        return $rows->map(fn ($r) => [
            'business_id' => $r[0]->business_id,
            'business' => $names[$r[0]->business_id] ?? $r[0]->label,
            'owner_user_id' => (int) $r[0]->user_id,
            'reasons' => $r[1],
            'last_activity_at' => $r[0]->last_activity_at?->toIso8601String(),
        ])->values()->all();
    }
}
