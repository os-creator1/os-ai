<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Enums\Opportunity\OpportunityFreshness;
use App\Enums\Opportunity\OpportunityStatus;
use App\Library\Growth\GrowthRuleRegistry;
use App\Library\PlatformOwner\PlatformOwnerAuthority;
use App\Models\Opportunity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Platform-wide business intelligence for the private owner surface (Session
 * 2). Aggregate counts only — no Business, person, record or amount. Refuses
 * anyone PlatformOwnerAuthority does not accept. Session 2 owns the route and
 * owner authentication; this is the data behind it.
 *
 * Shape is versioned (SCHEMA); see docs/insights/BUSINESS-INTELLIGENCE.md.
 * A figure that cannot be computed is null, never zero.
 */
class PlatformInsights
{
    public const SCHEMA = 1;

    public function __construct(private readonly PlatformOwnerAuthority $authority)
    {
    }

    /** @return array<string, mixed> */
    public function report(int $actorUserId, ?CarbonImmutable $now = null): array
    {
        $this->authority->assertAdministrator($actorUserId);
        $now ??= CarbonImmutable::now();

        return [
            'schema' => self::SCHEMA,
            'generated_at' => $now->toIso8601String(),
            'businesses' => $this->activity($now),
            'onboarding' => $this->onboarding(),
            'feature_adoption' => $this->adoption($now),
            'trials' => $this->trials($now),
            'problems' => $this->problems(null),
            'setup_problems' => $this->problems(['setup']),
        ];
    }

    /** @return array<int, array{type: string, title: string, businesses: int, findings: int}> */
    public function summary(int $actorUserId): array
    {
        $this->authority->assertAdministrator($actorUserId);

        return $this->problems(null);
    }

    /** Business ids with a new lead, appointment or message in [from, to), as one UNION. */
    private function activeIds(CarbonImmutable $from, CarbonImmutable $to): \Illuminate\Database\Query\Builder
    {
        $between = fn ($q, string $column) => $q->where($column, '>=', $from)->where($column, '<', $to);

        return $between(DB::table('crm_opportunities'), 'created_at')->select('business_id')
            ->union($between(DB::table('reports')->whereNotNull('business_id'), 'created_at')->select('business_id'))
            ->union($between(DB::table('appointments as a')->join('business_locations as l', 'l.id', '=', 'a.business_location_id'), 'a.created_at')->select('l.business_id'));
    }

    private function activity(CarbonImmutable $now): array
    {
        $active = fn (CarbonImmutable $from, CarbonImmutable $to) => DB::table('businesses')->where('status', 'active')
            ->whereIn('id', $this->activeIds($from, $to))->count();
        $total = DB::table('businesses')->where('status', 'active')->count();
        $current = $active($now->subDays(30), $now);

        return [
            'total_active_status' => $total,
            'active_30_days' => $current,
            'active_previous_30_days' => $active($now->subDays(60), $now->subDays(30)),
            'inactive_30_days' => $total - $current,
            'new_30_days' => DB::table('businesses')->where('created_at', '>=', $now->subDays(30))->count(),
            'definition' => 'Active means a new lead, appointment or message in the period.',
        ];
    }

    private function onboarding(): array
    {
        $byStatus = DB::table('customer_onboardings')->where('is_required', true)->groupBy('status')
            ->selectRaw('status, COUNT(*) AS c')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all();
        $total = array_sum($byStatus);

        return [
            'required' => $total,
            'by_status' => $byStatus,
            'completion_percent' => $total === 0 ? null : (int) round((int) ($byStatus['completed'] ?? 0) * 100 / $total),
            'stuck_at_step' => DB::table('customer_onboardings')->where('is_required', true)->whereNotIn('status', ['completed', 'dismissed'])
                ->whereNotNull('current_step')->groupBy('current_step')->selectRaw('current_step, COUNT(*) AS c')->orderByDesc('c')->limit(10)
                ->pluck('c', 'current_step')->map(fn ($c) => (int) $c)->all(),
        ];
    }

    /** Businesses using each module in the last 30 days, from that module's own rows. */
    private function adoption(CarbonImmutable $now): array
    {
        $since = $now->subDays(30);
        $sources = [
            'crm' => ['crm_opportunities', 'created_at'],
            'messaging' => ['reports', 'created_at'],
            'payments_contracts' => ['business_documents', 'created_at'],
            'newsletters' => ['newsletters', 'created_at'],
            'forms' => ['form_submissions', 'created_at'],
            'automations' => ['automation_workflows', 'updated_at'],
        ];
        $out = [];

        foreach ($sources as $feature => [$table, $column]) {
            $out[$feature] = DB::table($table)->where($column, '>=', $since)->distinct()->count('business_id');
        }

        $out['calendar'] = DB::table('appointments as a')->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('a.created_at', '>=', $since)->distinct()->count('l.business_id');
        $out['website'] = DB::table('websites')->where('status', 'published')->distinct()->count('business_id');

        arsort($out);

        return $out;
    }

    /** Of trials that ended in the window, how many workspaces went on to an active paid subscription. */
    private function trials(CarbonImmutable $now): array
    {
        $rows = function (CarbonImmutable $from, CarbonImmutable $to): array {
            $ended = DB::table('platform_subscriptions')->whereNotNull('trial_ends_at')
                ->where('trial_ends_at', '>=', $from)->where('trial_ends_at', '<', $to);
            $total = (clone $ended)->count();
            $converted = (clone $ended)->whereIn('status', ['active', 'past_due'])->count();

            return ['ended' => $total, 'converted' => $converted, 'percent' => $total < 5 ? null : (int) round($converted * 100 / $total)];
        };

        return [
            'last_90_days' => $rows($now->subDays(90), $now),
            'previous_90_days' => $rows($now->subDays(180), $now->subDays(90)),
            'note' => 'A conversion rate is shown only when at least five trials ended.',
        ];
    }

    /**
     * @param  array<int, string>|null  $only  'setup' keeps findings that come from unfinished configuration
     * @return array<int, array{type: string, title: string, businesses: int, findings: int}>
     */
    private function problems(?array $only): array
    {
        $setup = ['booking.type_not_ready:v1', 'website.not_published:v1', 'ads.connection_needed:v1', 'reviews.no_review_link:v1',
            'leads.missing_information:v1', 'website.tracking_missing:v1', 'website.domain_problem:v1', 'automations.missing_followup:v1'];

        return Opportunity::query()
            ->whereIn('worker_key', GrowthRuleRegistry::workerKeys())
            ->where('freshness', OpportunityFreshness::Current->value)
            ->whereIn('status', [OpportunityStatus::Open->value, OpportunityStatus::AwaitingApproval->value])
            ->when($only !== null, fn ($q) => $q->whereIn('type', $setup))
            ->groupBy('type')
            ->selectRaw('type, COUNT(DISTINCT business_id) AS businesses, COUNT(*) AS findings')
            ->orderByDesc('businesses')
            ->get()
            ->filter(fn ($r) => GrowthRuleRegistry::find($r->type) !== null)
            ->map(fn ($r) => [
                'type' => (string) $r->type,
                'title' => GrowthRuleRegistry::find($r->type)->definition()->title,
                'businesses' => (int) $r->businesses,
                'findings' => (int) $r->findings,
            ])
            ->values()
            ->all();
    }
}
