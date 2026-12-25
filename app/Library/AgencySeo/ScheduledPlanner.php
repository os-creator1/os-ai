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

        return $queued + $this->queueSelfManaged(self::PER_RUN - $queued, $queued);
    }

    /** Businesses that chose a mode for their own profile. */
    private function queueSelfManaged(int $room, int $offset): int
    {
        $queued = 0;
        $self = app(\App\Library\GbpAutopilot\SelfManaged::class);
        $rows = \App\Models\GbpAutomationSetting::query()
            ->join('businesses', fn ($j) => $j->on('businesses.id', '=', 'gbp_automation_settings.business_id')
                ->on('businesses.workspace_id', '=', 'gbp_automation_settings.agency_workspace_id'))
            ->orderBy('gbp_automation_settings.id')->get(['businesses.id as business_id', 'businesses.workspace_id as workspace_id']);
        foreach ($rows as $row) {
            if ($queued >= $room) {
                break;
            }
            $business = \App\Models\Business::query()->find($row->business_id);
            $settings = $this->context->settings((int) $row->workspace_id);
            if ($business === null || $self->link($business) === null || $settings->paused_at !== null || ! $settings->automation_enabled) {
                continue;
            }
            $client = AgencySeoClientSetting::query()->firstOrCreate(['agency_workspace_id' => $row->workspace_id, 'business_id' => $business->id]);
            if ($client->paused_at !== null || $client->next_run_at?->isFuture()) {
                continue;
            }
            $client->update(['next_run_at' => now()->addDay()->addMinutes($business->id % 120)]);
            RefreshAgencySeoClient::dispatch((int) $row->workspace_id, (int) $business->id)->delay(now()->addSeconds(($offset + $queued) * 15));
            $queued++;
        }

        return $queued;
    }
}
