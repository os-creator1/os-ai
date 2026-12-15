<?php

namespace App\Library\AgencyOutreach;

use App\Enums\AgencyProspecting\AgencyProspectCampaignStatus;
use App\Enums\AgencyProspecting\AgencyProspectStatus;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectBooking;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use App\Models\User;
use App\Models\Workspace;

/**
 * The ONLY way a Booked prospect becomes Active again: a deliberate, confirmed owner action after the call fell through
 * (every booking cancelled or a no-show). Nothing automatic ever calls it.
 *
 * It flips the prospect's status and records who did it; it never touches the historical conversion (the credited
 * member stays Booked and stamped), never revives a stale follow-up timer or a failed ledger row, and sends nothing. The
 * prospect can then be enrolled in a campaign through the normal, eligibility-checked Enroll action.
 */
final class OutreachReEngagement
{
    public const REASONS = [
        'not_booked' => 'This prospect is not marked as booked.',
        'stopped' => 'This prospect opted out or was stopped; that is permanent here.',
        'no_business' => 'Your Outreach business is not ready.',
        'opted_out' => 'This number is on your opt-out list.',
        'existing_client' => 'This prospect is an existing client.',
        'upcoming_appointment' => 'This prospect still has an upcoming appointment.',
        'no_missed_booking' => 'Only a prospect whose booked call was cancelled or missed can be re-engaged.',
        'booking_active' => 'A booking is still active or was held.',
        'messages_pending' => 'A message to this prospect is still pending.',
        'no_active_campaign' => 'There is no active managed campaign to enrol them in.',
    ];

    public function __construct(private readonly OutreachBookingDetector $detector, private readonly OutreachExistingClients $clients)
    {
    }

    /** The reason this prospect cannot be re-engaged right now, or null when it can. */
    public function blockedReason(AgencyProspect $prospect): ?string
    {
        if ($prospect->status === AgencyProspectStatus::Stopped || $prospect->stopped_at !== null || $prospect->stop_reason !== null) {
            return 'stopped';
        }

        if ($prospect->status !== AgencyProspectStatus::Booked) {
            return 'not_booked';
        }

        $workspace = Workspace::query()->find($prospect->workspace_id);
        $business = $workspace === null ? null : AgencyOutreachBusinessResolver::forWorkspace($workspace);

        if ($business === null) {
            return 'no_business';
        }

        if (OutreachEligibility::blacklisted($business, $prospect)) {
            return 'opted_out';
        }

        if ($this->clients->blocksProspect($prospect)) {
            return 'existing_client';
        }

        if ($this->detector->liveAppointmentFor($prospect, $business) !== null) {
            return 'upcoming_appointment';
        }

        $statuses = AgencyProspectBooking::query()->where('workspace_id', $prospect->workspace_id)->where('prospect_id', $prospect->id)->pluck('status');

        if ($statuses->isEmpty() || ! $statuses->contains(fn ($s) => in_array($s, ['cancelled', 'no_show'], true))) {
            return 'no_missed_booking';
        }

        if ($statuses->contains(fn ($s) => in_array($s, ['scheduled', 'completed', 'manual'], true))) {
            return 'booking_active';
        }

        $memberIds = AgencyProspectCampaignMember::query()->where('workspace_id', $prospect->workspace_id)->where('prospect_id', $prospect->id)->pluck('id');

        $pending = AgencyProspectMessage::query()->whereIn('campaign_member_id', $memberIds)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where(fn ($q) => $q->where('status', AgencyProspectMessage::STATUS_PENDING)
                ->orWhere(fn ($p) => $p->where('status', AgencyProspectMessage::STATUS_PAUSED)->where('source', '!=', AgencyProspectMessage::SOURCE_MANUAL)))
            ->exists();

        if ($pending) {
            return 'messages_pending';
        }

        $campaign = AgencyProspectCampaign::query()->where('workspace_id', $prospect->workspace_id)
            ->where('status', AgencyProspectCampaignStatus::Active->value)->get()->first(fn ($c) => $c->isManaged());

        return $campaign === null ? 'no_active_campaign' : null;
    }

    /**
     * Call inside the caller's prospect row lock. Returns the refusal reason, or null once the prospect is Active again.
     */
    public function reEngage(AgencyProspect $prospect, ?User $by): ?string
    {
        $reason = $this->blockedReason($prospect);

        if ($reason !== null) {
            return $reason;
        }

        $prospect->update(['status' => AgencyProspectStatus::Active->value]);

        // History lives on the booking it follows; the booking, its credit and its timestamps are untouched.
        $row = AgencyProspectBooking::query()->where('workspace_id', $prospect->workspace_id)->where('prospect_id', $prospect->id)->orderByDesc('id')->first();
        $evidence = (array) ($row?->evidence ?? []);
        $evidence['re_engagements'][] = ['at' => now()->toIso8601String(), 'by_user_id' => $by?->id];
        $row?->update(['evidence' => $evidence]);

        return null;
    }
}
