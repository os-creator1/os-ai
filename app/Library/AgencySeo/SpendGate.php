<?php

namespace App\Library\AgencySeo;

use App\Library\Seo\Rank\PlatformDataSpend;
use App\Models\AgencySeoAuthorization;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Every recurring paid operation goes through here: it needs the agency owner's standing authorization, stays under
 * that authorization's monthly maximum and the agency/client caps, and is recorded once per idempotency key, so a
 * retried job can never pay twice.
 */
final class SpendGate
{
    public const KEYWORD_RESEARCH = 'keyword_research';

    public const GEO_SCHEDULE = 'geo_schedule';

    public const AI_CONTENT = 'ai_content';

    public const REPORT_EMAIL = 'report_email'; // not a spend: consent to send

    /** The automation setting that must not be Disabled for each kind of recurring purchase. */
    private const PERMISSIONS = [self::KEYWORD_RESEARCH => 'keyword_research', self::GEO_SCHEDULE => 'geo_scan', self::AI_CONTENT => 'content_preparation'];

    public function __construct(private readonly AgencySeoContext $context) {}

    /** @param  array<string, mixed>  $terms */
    public function authorize(User $owner, Workspace $agency, ?Business $business, string $kind, array $terms, int $maxMonthlyMicros): AgencySeoAuthorization
    {
        if (! $this->context->maySpend($owner, $agency)) {
            throw new ExecutionRefused('Only the agency owner can authorize this.');
        }
        if ($business !== null && (($link = $this->context->relationship((int) $agency->id, $business)) === null || \App\Library\GbpAutopilot\SelfManaged::is($link))) {
            throw new ExecutionRefused('That client is not available.');
        }

        return DB::transaction(function () use ($owner, $agency, $business, $kind, $terms, $maxMonthlyMicros) {
            DB::table('workspaces')->where('id', $agency->id)->lockForUpdate()->first();
            $this->revoke((int) $agency->id, $business?->id, $kind);

            return AgencySeoAuthorization::query()->create(['agency_workspace_id' => $agency->id, 'business_id' => $business?->id, 'kind' => $kind,
                'terms' => $terms, 'max_monthly_micros' => $maxMonthlyMicros, 'approved_by_user_id' => $owner->id, 'approved_at' => now(), 'next_run_at' => now()]);
        });
    }

    public function revoke(int $agencyId, ?int $businessId, string $kind): int
    {
        return AgencySeoAuthorization::query()->where('agency_workspace_id', $agencyId)->where('business_id', $businessId)
            ->where('kind', $kind)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** The authorization covering this client: its own first, else the agency-wide one. */
    public function active(int $agencyId, ?int $businessId, string $kind): ?AgencySeoAuthorization
    {
        return AgencySeoAuthorization::query()->where('agency_workspace_id', $agencyId)->where('kind', $kind)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('business_id')->orWhere('business_id', $businessId))
            ->orderByRaw('business_id is null')->first();
    }

    public static function spentThisMonth(int $agencyId, string $kind, ?int $businessId = null): int
    {
        // Scheduled map scans are recorded as scans (which AgencyBudget already counts), not in the spend table.
        if ($kind === self::GEO_SCHEDULE) {
            return (int) DB::table('agency_seo_geo_scans')->where('agency_workspace_id', $agencyId)->where('idempotency_key', 'like', 'sched:%')
                ->where('created_at', '>=', now()->startOfMonth())->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
                ->sum(DB::raw('coalesce(actual_micros, reserved_micros)'))
                // Plus those moved to the spend table when a client's account was deleted.
                + (int) DB::table('agency_seo_spend')->where('agency_workspace_id', $agencyId)->where('kind', $kind)
                    ->where('status', '!=', 'released')->where('created_at', '>=', now()->startOfMonth())
                    ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))->sum('micros');
        }

        return (int) DB::table('agency_seo_spend')->where('agency_workspace_id', $agencyId)->where('kind', $kind)
            ->where('status', '!=', 'released')->where('created_at', '>=', now()->startOfMonth())
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))->sum('micros');
    }

    /** Why a paid run may not happen now, or null. */
    public function refusal(int $agencyId, Business $business, string $kind, int $estimateMicros): ?string
    {
        $auth = $this->active($agencyId, (int) $business->id, $kind);
        if ($auth === null) {
            return 'The agency owner has not authorized this recurring spending.';
        }
        $agency = Workspace::query()->find($agencyId);
        $approver = User::query()->find($auth->approved_by_user_id);
        if ($agency === null || $approver === null || (int) $agency->owner_user_id !== (int) $approver->id || ! $this->context->eligible($agency)
            || $this->context->relationship($agencyId, $business) === null) {
            return 'The authorization no longer applies.';
        }
        if ($this->context->paused($agencyId, (int) $business->id)) {
            return 'Automation is paused.';
        }
        if (isset(self::PERMISSIONS[$kind]) && $this->context->decision($agencyId, (int) $business->id, self::PERMISSIONS[$kind]) === Permissions::DISABLED) {
            return 'This is switched off in Automation settings.';
        }
        // A client authorization limits that client; an agency-wide one limits the agency's total for this kind.
        if (self::spentThisMonth($agencyId, $kind, $auth->business_id === null ? null : (int) $business->id) + $estimateMicros > $auth->max_monthly_micros) {
            return 'The monthly maximum you authorized would be exceeded.';
        }

        // Provider data also counts against the platform owner's ceilings.
        if (($kind === self::GEO_SCHEDULE || $kind === self::KEYWORD_RESEARCH)
            && ($platform = PlatformDataSpend::refusal($agencyId, $estimateMicros)) !== null) {
            return $platform;
        }

        return AgencyBudget::refusal($agencyId, (int) $business->id, $estimateMicros);
    }

    /**
     * Reserve, run, settle. Returns null when this key was already paid for.
     *
     * A failure keeps whatever was, or may have been, charged; only a run that certainly cost nothing is released
     * and may be tried again.
     *
     * @param  \Closure(SpendMeter): array{0: mixed, 1: int}  $operation  returns [result, actual micros]
     */
    public function run(int $agencyId, Business $business, string $kind, int $estimateMicros, string $key, \Closure $operation): mixed
    {
        $id = DataSpendLock::run(function () use ($agencyId, $business, $kind, $estimateMicros, $key) {
            // Locking the agency row makes two workers agree about the remaining budget.
            DB::table('workspaces')->where('id', $agencyId)->lockForUpdate()->first();
            if (($reason = $this->refusal($agencyId, $business, $kind, $estimateMicros)) !== null) {
                throw new ExecutionRefused($reason);
            }
            DB::table('agency_seo_spend')->where('idempotency_key', $key)->where('status', 'released')->delete();
            try {
                return DB::table('agency_seo_spend')->insertGetId(['agency_workspace_id' => $agencyId, 'business_id' => $business->id, 'kind' => $kind,
                    'micros' => $estimateMicros, 'status' => 'reserved', 'idempotency_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                return null;
            }
        });
        if ($id === null) {
            return null;
        }

        $meter = new SpendMeter;
        try {
            [$result, $actual] = $operation($meter);
        } catch (\Throwable $e) {
            // With no per-request record, only an explicit refusal is known to have cost nothing.
            $owed = $meter->used() ? $meter->owed() : ($e instanceof ExecutionRefused ? 0 : $estimateMicros);
            DB::table('agency_seo_spend')->where('id', $id)->update(['updated_at' => now()] + ($owed === 0 ? ['status' => 'released']
                : ['status' => $meter->used() && ! $meter->uncertain() ? 'spent' : 'reserved', 'micros' => $owed]));
            throw $e;
        }
        DB::table('agency_seo_spend')->where('id', $id)->update(['status' => 'spent', 'micros' => $actual, 'updated_at' => now()]);

        return $result;
    }
}
