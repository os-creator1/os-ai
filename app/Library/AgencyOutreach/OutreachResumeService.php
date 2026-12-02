<?php

namespace App\Library\AgencyOutreach;

use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use App\Models\Workspace;

/**
 * Re-sends what was held back for lack of funds (contract §12): ledger rows with
 * status `paused`, under the SAME operation key they were first claimed with, so the
 * managed dispatcher's idempotency means a message is never sent twice — not by a
 * second resume, not by a funded wallet racing a retry.
 *
 * Called after the Agency funds the wallet / resumes the campaign. Safe to call at any
 * time: nothing paused means nothing happens. Stops at the first send the wallet still
 * refuses (every later one would be refused the same way).
 */
final class OutreachResumeService
{
    public function __construct(
        private readonly OutreachSendPipeline $pipeline,
        private readonly AgencyOutreachReadiness $readiness,
    ) {
    }

    /**
     * Why held sends cannot be resumed right now, or null. The shared checks (sender, verification, wallet, business) always
     * apply; the script check is made for each campaign that actually has a held message, against the messages THAT campaign
     * sends (its own copy, or its opener in opener-only mode) — the same checklist Start and Resume use. With nothing held the
     * Workspace checklist applies, as before.
     */
    public function blockingReason(Workspace $workspace): ?string
    {
        $heldMembers = AgencyProspectMessage::query()
            ->where('workspace_id', (int) $workspace->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('status', AgencyProspectMessage::STATUS_PAUSED)
            ->whereNotNull('campaign_member_id')
            ->select('campaign_member_id');

        $campaigns = AgencyProspectCampaign::query()
            ->where('workspace_id', (int) $workspace->id)
            ->whereIn('id', AgencyProspectCampaignMember::query()->whereIn('id', $heldMembers)->select('campaign_id'))
            ->orderBy('id')
            ->get();

        if ($campaigns->isEmpty()) {
            return $this->readiness->forWorkspace($workspace)->firstBlockingReason();
        }

        foreach ($campaigns as $campaign) {
            $reason = $this->readiness->forWorkspace($workspace, $campaign)->firstBlockingReason();

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /** @return int how many paused messages were sent now */
    public function resumePausedSends(Workspace $workspace): int
    {
        $ids = AgencyProspectMessage::query()
            ->where('workspace_id', (int) $workspace->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('status', AgencyProspectMessage::STATUS_PAUSED)
            ->orderBy('id')
            ->pluck('id');

        $sent = 0;

        foreach ($ids as $id) {
            $result = $this->pipeline->resume((int) $id);

            if ($result === null) {
                continue;
            }

            if ($result->sent()) {
                $sent++;

                continue;
            }

            // Only a wallet refusal stops the batch (every later send would be refused the same way);
            // a rate-limited send is simply deferred again and the others carry on.
            if ($result->send?->status === OutreachSendResult::PAUSED
                && ! in_array($result->send->reason, [OutreachSendBudget::REASON_RATE, OutreachSendBudget::REASON_OPENER_CAP], true)) {
                break;
            }
        }

        return $sent;
    }
}
