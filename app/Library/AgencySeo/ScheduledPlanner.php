<?php

namespace App\Library\AgencySeo;

use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Jobs\AgencySeo\RefreshAgencySeoClient;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\AgencySeoClientSetting;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Finds the clients due for their daily refresh and queues them, spread out so one agency with a hundred clients
 * never hits the database or a provider all at once. New links are picked up here automatically (auto onboarding).
 */
final class ScheduledPlanner
{
    public const PER_RUN = 40;

    public function __construct(
        private readonly AgencySeoContext $context,
        private readonly AgencySeoBoard $board,
    ) {}

    public function queueDue(): int
    {
        $queued = 0;
        $agencies = DB::table('agency_client_workspace_relationships')->where('status', AgencyClientRelationshipStatus::Active->value)
            ->distinct()->orderBy('agency_workspace_id')->pluck('agency_workspace_id');

        foreach ($agencies as $agencyId) {
            $agency = Workspace::query()->find($agencyId);
            if ($agency === null || ! $this->context->eligible($agency)) {
                continue;
            }
            $settings = $this->context->settings((int) $agencyId);
            if ($settings->paused_at !== null || ! $settings->automation_enabled) {
                continue;
            }
            $known = AgencySeoClientSetting::query()->where('agency_workspace_id', $agencyId)->get()->keyBy('business_id');

            foreach ($this->board->businesses($agency) as $business) {
                if ($queued >= self::PER_RUN) {
                    return $queued;
                }
                $client = $known->get($business->id);
                if (($client === null && ! $settings->auto_onboard) || $client?->paused_at !== null || $client?->next_run_at?->isFuture()) {
                    continue;
                }
                // Claim before dispatch so two overlapping runs cannot queue the same client twice.
                $row = AgencySeoClientSetting::query()->firstOrCreate(['agency_workspace_id' => $agencyId, 'business_id' => $business->id]);
                $row->update(['next_run_at' => now()->addDay()->addMinutes($business->id % 120)]);
                RefreshAgencySeoClient::dispatch((int) $agencyId, (int) $business->id)->delay(now()->addSeconds($queued * 15));
                $queued++;
            }
        }

        return $queued;
    }
}
