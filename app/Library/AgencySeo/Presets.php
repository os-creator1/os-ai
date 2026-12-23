<?php

namespace App\Library\AgencySeo;

use App\Library\AgencySeo\Content\AiWriter;
use App\Library\AgencySeo\Research\KeywordResearchRunner;
use App\Library\Seo\Rank\AgencyRankCadence;
use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Library\Seo\SeoConfig;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoClientSetting;
use App\Models\Business;
use App\Models\SeoRankTarget;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Agency-wide automation presets: one owner approval, after seeing the estimated monthly cost, sets up a client's rank
 * tracking, map grids, research, AI and report email. It only ever creates the same authorizations the owner could
 * create by hand, under the same caps, so every later spend is checked exactly as before. Work the preset cannot set up
 * yet (no map position, a switch off) is retried by the daily audit and shown on the client.
 */
final class Presets
{
    public const RADIUS_KM = 5;

    public function __construct(
        private readonly AgencySeoContext $context,
        private readonly GeoScanner $scanner,
        private readonly GeoSchedule $grids,
        private readonly SpendGate $gate,
        private readonly RankPackage $packages,
        private readonly ReportDelivery $delivery,
        private readonly KeywordResearchRunner $research,
        private readonly ClientFacts $facts,
    ) {}

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return (array) config('agency_seo.presets');
    }

    public static function competitorLimit(?string $preset): int
    {
        return (int) (self::all()[$preset]['competitors'] ?? KeywordResearchRunner::COMPETITORS);
    }

    /** @return array{rank: int, grids: int, research: int, ai: int, total: int} micro-USD per client per month, upper bound */
    public function estimate(string $preset, bool $ai, int $cadenceDays = AgencyRankCadence::DEFAULT_DAYS): array
    {
        $p = self::all()[$preset] ?? throw new ExecutionRefused('Choose a preset.');
        $lines = [
            'rank' => $this->packages->monthlyCost($p['keywords'], $cadenceDays),
            'grids' => $this->grids->monthlyCost($p['grid_keywords'], $p['grid_size'], $p['grid_frequency']),
            'research' => KeywordResearchRunner::estimate(KeywordResearchRunner::MAX_PHRASES, true, $p['competitors']),
            'ai' => $ai ? (int) config('agency_seo.preset_ai_monthly_micros') : 0,
        ];

        return $lines + ['total' => array_sum($lines)];
    }

    private const OVER_AUTOMATIC_MAXIMUM = 'Adding this client would pass the monthly total you approved for automatic setup.';

    /** The client cap a preset sets: its estimate plus a quarter of headroom, rounded up to 10 cents. */
    public function clientCap(string $preset, bool $ai): int
    {
        return (int) ceil($this->estimate($preset, $ai)['total'] * 1.25 / 100_000) * 100_000;
    }

    /** Monthly estimate already committed to linked preset clients, at their check frequency, leaving out the ones being changed. */
    public function committed(int $agencyId, array $exceptBusinessIds = []): int
    {
        $linked = Business::query()->whereIn('workspace_id', AgencyClientWorkspaceRelationship::query()->where('agency_workspace_id', $agencyId)
            ->where('status', AgencyClientRelationshipStatus::Active->value)->select('client_workspace_id'))->select('id');

        return AgencySeoClientSetting::query()->where('agency_workspace_id', $agencyId)->whereNotNull('preset')
            ->whereIn('business_id', $linked)->whereNotIn('business_id', $exceptBusinessIds)->get()
            ->sum(fn (AgencySeoClientSetting $c) => isset(self::all()[$c->preset])
                ? $this->estimate($c->preset, $c->preset_ai, $c->rank_cadence_days ?? AgencyRankCadence::DEFAULT_DAYS)['total'] : 0);
    }

    /** The most the platform lets one agency spend a month: its per-agency ceiling, within the platform-wide one. */
    public static function platformLimit(): int
    {
        $config = app(SeoConfig::class);

        return min($config->rankWorkspaceMonthlyCapMicros(), $config->rankGlobalMonthlyCapMicros());
    }

    /** The most this agency may spend a month: its own cap, never above the platform ceiling. */
    public function limit(int $agencyId): int
    {
        $platform = self::platformLimit();
        $own = $this->context->settings($agencyId)->monthly_cap_micros;

        return $own === null ? $platform : min($platform, (int) $own);
    }

    /**
     * @param  list<Business>  $businesses
     * @return int clients set up
     */
    public function assign(User $owner, Workspace $agency, array $businesses, string $preset, bool $ai, bool $email, ?int $automaticMaxMicros = null): int
    {
        if (! $this->context->maySpend($owner, $agency)) {
            throw new ExecutionRefused('Only the agency owner can activate a preset.');
        }
        $each = $this->estimate($preset, $ai)['total'];
        $businesses = array_values(array_filter($businesses, fn (Business $b) => $this->context->relationship((int) $agency->id, $b) !== null));
        if ($businesses === []) {
            throw new ExecutionRefused('Choose at least one client.');
        }

        $assigned = DB::transaction(function () use ($owner, $agency, $businesses, $preset, $ai, $email, $each, $automaticMaxMicros) {
            DB::table('workspaces')->where('id', $agency->id)->lockForUpdate()->first();
            if ($automaticMaxMicros !== null) {
                // Automatic setup never overrides a choice made meanwhile, and re-checks its own maximum here.
                $businesses = array_values(array_filter($businesses, function (Business $b) use ($agency) {
                    $c = $this->context->clientSettings((int) $agency->id, (int) $b->id);

                    return $c->preset === null && ! $c->preset_opted_out;
                }));
                if ($businesses !== [] && $this->committed((int) $agency->id, array_map(fn ($b) => $b->id, $businesses)) + $each * count($businesses) > $automaticMaxMicros) {
                    throw new ExecutionRefused(self::OVER_AUTOMATIC_MAXIMUM);
                }
            }
            $total = $this->committed((int) $agency->id, array_map(fn ($b) => $b->id, $businesses)) + $each * count($businesses);
            if ($total > $this->limit((int) $agency->id)) {
                throw new ExecutionRefused('That would be an estimated '.AgencyBudget::money($total).' a month, above your limit of '
                    .AgencyBudget::money($this->limit((int) $agency->id)).'. Raise the agency cap, or the platform limit, first. Nothing was changed.');
            }
            foreach ($businesses as $business) {
                $client = $this->context->clientSettings((int) $agency->id, (int) $business->id);
                $client->fill(['preset' => $preset, 'preset_ai' => $ai, 'preset_email' => $email, 'preset_approved_by_user_id' => $owner->id,
                    'preset_opted_out' => false, 'preset_excluded' => null, 'preset_pending' => null,
                    'rank_cadence_days' => AgencyRankCadence::DEFAULT_DAYS, 'monthly_cap_micros' => $this->clientCap($preset, $ai)])->save();
                ActivityLog::record((int) $agency->id, (int) $business->id, 'settings', 'The '.self::all()[$preset]['label'].' preset was activated.',
                    ['actor_user_id' => $owner->id, 'trigger' => 'manual']);
            }

            return $businesses;
        });
        $businesses = $assigned;
        foreach ($businesses as $business) {
            // The chosen preset replaces whatever was authorized before, then tracked searches above its number stop.
            foreach ([SpendGate::KEYWORD_RESEARCH, SpendGate::GEO_SCHEDULE, SpendGate::AI_CONTENT, SpendGate::REPORT_EMAIL] as $kind) {
                $this->gate->revoke((int) $agency->id, (int) $business->id, $kind);
            }
            $link = $this->context->relationship((int) $agency->id, $business);
            $excess = SeoRankTarget::query()->where('business_id', $business->id)->where('tracking_state', 'tracking')->whereNotNull('agency_approval')
                ->orderBy('id')->get()->slice(self::all()[$preset]['keywords'])->pluck('id')->all();
            if ($excess !== []) {
                AgencyRankApproval::stop((int) $link->id, $excess);
            }
            AgencyRankApproval::recadence($agency, $business, AgencyRankCadence::DEFAULT_DAYS);
            $this->apply($agency, $business);
        }

        return count($businesses);
    }

    /** Stop applying a preset to a client and withdraw what it authorized. Tracked searches and history stay. */
    public function remove(User $owner, Workspace $agency, Business $business): void
    {
        if (! $this->context->maySpend($owner, $agency)) {
            throw new ExecutionRefused('Only the agency owner can change presets.');
        }
        $client = $this->context->clientSettings((int) $agency->id, (int) $business->id);
        $client->fill(['preset' => null, 'preset_opted_out' => true, 'preset_pending' => null, 'preset_ai' => false, 'preset_email' => false])->save();
        foreach ([SpendGate::KEYWORD_RESEARCH, SpendGate::GEO_SCHEDULE, SpendGate::AI_CONTENT, SpendGate::REPORT_EMAIL] as $kind) {
            $this->gate->revoke((int) $agency->id, (int) $business->id, $kind);
        }
        $link = $this->context->relationship((int) $agency->id, $business);
        if ($link !== null) {
            AgencyRankApproval::stop((int) $link->id);
        }
    }

    /** Create whatever the client's preset still lacks, under the owner's approval. Safe to run any number of times. */
    public function apply(Workspace $agency, Business $business): void
    {
        $agencyId = (int) $agency->id;
        $client = $this->context->clientSettings($agencyId, (int) $business->id);
        $p = self::all()[$client->preset] ?? null;
        $owner = User::query()->find($client->preset_approved_by_user_id);
        $link = $this->context->relationship($agencyId, $business);
        if ($p === null || $owner === null || $link === null || ! $this->context->maySpend($owner, $agency)
            || $this->context->paused($agencyId, (int) $business->id)) {
            return;
        }
        $excluded = (array) $client->preset_excluded;
        $facts = $this->facts->gather($business);
        $pending = [];
        $try = function (string $label, \Closure $step) use (&$pending): void {
            try {
                if (($why = $step()) !== null) {
                    $pending[$label] = $why;
                }
            } catch (ExecutionRefused $e) {
                $pending[$label] = $e->getMessage();
            }
        };
        $missing = fn (string $kind): bool => ! in_array($kind, $excluded, true)
            && $this->gate->active($agencyId, (int) $business->id, $kind)?->business_id === null;

        if ($missing(SpendGate::KEYWORD_RESEARCH)) {
            $try('Keyword and competitor research', function () use ($owner, $agency, $business, $p) {
                if (! $this->research->available()) {
                    return 'Paid research is switched off on this server.';
                }
                $this->gate->authorize($owner, $agency, $business, SpendGate::KEYWORD_RESEARCH, ['preset' => true],
                    KeywordResearchRunner::estimate(KeywordResearchRunner::MAX_PHRASES, true, $p['competitors']));

                return null;
            });
        }
        if ($missing(SpendGate::GEO_SCHEDULE)) {
            $try('Map grids', function () use ($owner, $agency, $business, $p, $facts) {
                $phrases = array_slice(array_column(KeywordResearch::candidates($facts), 'phrase'), 0, $p['grid_keywords']);
                if ($phrases === []) {
                    return 'Add services and a city for this client first.';
                }
                if ($business->locations()->whereNotNull('latitude')->doesntExist()) {
                    return 'This client has no map position saved for its location.';
                }
                $this->grids->authorize($owner, $agency, $business, $phrases, $p['grid_size'], self::RADIUS_KM, $p['grid_frequency']);

                return null;
            });
        }
        if ($client->preset_ai && $missing(SpendGate::AI_CONTENT)) {
            $try('AI drafting', function () use ($owner, $agency, $business) {
                if (! AiWriter::enabled()) {
                    return 'AI drafting is switched off on this server. Template drafts are still prepared.';
                }
                $this->gate->authorize($owner, $agency, $business, SpendGate::AI_CONTENT, ['preset' => true], (int) config('agency_seo.preset_ai_monthly_micros'));

                return null;
            });
        }
        if ($client->preset_email && $missing(SpendGate::REPORT_EMAIL)) {
            $try('Report email', function () use ($owner, $agency, $business) {
                if (! ReportDelivery::enabled()) {
                    return 'Report email is switched off on this server.';
                }
                if (filter_var($business->email, FILTER_VALIDATE_EMAIL) === false) {
                    return 'This client has no email address saved.';
                }
                $this->delivery->authorize($owner, $agency, $business, [$business->email]);

                return null;
            });
        }
        if (! in_array('rank_tracking', $excluded, true) && $this->context->decision($agencyId, (int) $business->id, 'rank_tracking') !== Permissions::DISABLED) {
            $try('Rank tracking', function () use ($owner, $business, $link, $facts, $p) {
                $package = $this->packages->build($link, $business, $facts, $p['keywords']);
                if ($package !== null && isset($package['blocked'])) {
                    return $package['blocked'];
                }
                if ($package !== null) {
                    AgencyRankApproval::activate($owner, $business, $package);
                }
                $tracked = SeoRankTarget::query()->where('business_id', $business->id)->where('tracking_state', 'tracking')->count();

                return $tracked === 0 ? 'No searches could be tracked: add services and a city first.' : null;
            });
        }

        $client->preset_pending = $pending ?: null;
        $client->save();
    }

    /**
     * Give a newly linked client the preset the owner approved for new clients, when it fits both limits they set.
     * Clients linked before that approval, or removed by hand, are never touched.
     */
    public function assignNew(Workspace $agency, Business $business, AgencyClientWorkspaceRelationship $link): void
    {
        $policy = $this->context->settings((int) $agency->id)->preset_policy;
        $client = $this->context->clientSettings((int) $agency->id, (int) $business->id);
        $owner = User::query()->find($policy['approved_by'] ?? 0);
        if ($policy === null || $owner === null || $client->preset !== null || $client->preset_opted_out
            || ! isset(self::all()[$policy['preset']]) || ($link->established_at ?? $link->created_at)?->lt($policy['approved_at'])
            || ! $this->context->maySpend($owner, $agency)) {
            return;
        }
        $each = $this->estimate($policy['preset'], (bool) $policy['ai'])['total'];
        $reason = match (true) {
            $each > (int) $policy['max_client_micros'] => 'The preset costs more than the per-client maximum you approved.',
            $this->committed((int) $agency->id, [$business->id]) + $each > min((int) $policy['max_agency_micros'], $this->limit((int) $agency->id)) => self::OVER_AUTOMATIC_MAXIMUM,
            default => null,
        };
        if ($reason !== null) {
            if ($client->preset_pending === null) {
                ActivityLog::record((int) $agency->id, (int) $business->id, 'settings', 'Automatic setup skipped: '.$reason);
            }
            $client->preset_pending = ['Automatic setup' => $reason];
            $client->save();

            return;
        }
        try {
            $this->assign($owner, $agency, [$business], $policy['preset'], (bool) $policy['ai'], (bool) $policy['email'], (int) $policy['max_agency_micros']);
        } catch (ExecutionRefused $e) {
            $client->preset_pending = ['Automatic setup' => $e->getMessage()];
            $client->save();
        }
    }
}
