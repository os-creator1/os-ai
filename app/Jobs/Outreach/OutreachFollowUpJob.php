<?php

namespace App\Jobs\Outreach;

use App\Jobs\Base;
use App\Library\AgencyOutreach\OutreachEligibility;
use App\Library\AgencyOutreach\OutreachScript;
use App\Library\AgencyOutreach\OutreachSequence;
use App\Library\AgencyOutreach\OutreachScriptTokens;
use App\Library\AgencyOutreach\OutreachScriptRenderer;
use App\Library\AgencyOutreach\OutreachSendPipeline;
use App\Library\AgencyOutreach\OutreachSendPlan;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;

/**
 * The one follow-up after the calendar link was sent (contract §11).
 *
 * Dispatched delayed when message 3 goes out AND swept every five minutes
 * (`outreach:dispatch-due-followups`), so a lost job is recovered. Either way it is
 * exactly once per member: the ledger key `outreach:followup:{memberId}` is claimed under
 * the member lock, and a second run finds it and does nothing.
 *
 * Closed (the follow-up is cancelled, never sent): the member is booked / rejected / opted
 * out, the prospect replied after the link went out, the number is on Blacklists, the
 * prospect is no longer active, or follow-ups are switched off. Held (nothing sent, still
 * pending, retried by the sweeper): AI paused, campaign paused, not yet due, or the
 * Agency's Business / entitlement unavailable.
 */
class OutreachFollowUpJob extends Base
{
    /** Eligibility refusals that only HOLD the follow-up; any other refusal closes it. */
    private const HOLD = ['manual_hold', 'campaign_not_active', 'no_business', 'workspace_inactive', 'not_entitled', 'sequence_paused'];

    public function __construct(private readonly int $campaignMemberId)
    {
    }

    public function handle(OutreachEligibility $eligibility, OutreachSendPipeline $pipeline): void
    {
        $member = AgencyProspectCampaignMember::query()->where('id', $this->campaignMemberId)->first();

        if ($member === null
            || $member->followup_at === null
            || $member->followup_sent_at !== null
            || $member->followup_cancelled_at !== null) {
            return;
        }

        if ($member->followup_at->isFuture()) {
            return;
        }

        // A scheduling exchange owns this conversation: the generic nudge is suspended for good, never sent late.
        if ($member->isScheduling() || $member->stage === \App\Enums\AgencyProspecting\AgencyProspectStage::SchedulingConfirmation) {
            $this->cancel($member->id);

            return;
        }

        // Opener-only campaigns never send a follow-up: a timer that was armed (or a delayed job queued
        // before the mode was set) is closed here, before any message is composed.
        if ($member->campaign?->isOpenerOnly()) {
            $this->cancel($member->id);

            return;
        }

        $script = OutreachScript::forCampaign($member->workspace, $member->campaign);
        $sequence = OutreachSequence::forCampaign($member->workspace, $member->campaign);
        $step = $sequence->nextTimeStep($sequence->sentIdsFor($member));

        if ($step === null || $this->prospectRepliedSinceLink($member, $step['id'])) {
            $this->cancel($member->id);

            return;
        }

        $eligible = $eligibility->check($member, true);

        if (! $eligible->ok()) {
            if (! in_array($eligible->reason, self::HOLD, true)) {
                $this->cancel($member->id);
            }

            return;
        }

        // One ledger key per member and step (the legacy follow-up keeps its original key).
        $key = 'outreach:followup:' . $this->campaignMemberId
            . ($step['id'] === OutreachSequence::LEGACY_FOLLOWUP ? '' : ':' . $step['id']);

        if (AgencyProspectMessage::query()->where('operation_key', $key)->exists()) {
            return;
        }

        $body = OutreachScriptRenderer::render(OutreachScriptTokens::canonicalise((string) $step['body']), $eligible->workspace, $eligible->prospect, $eligible->campaign);

        if ($body === '') {
            $this->cancel($member->id);

            return;
        }

        $result = $pipeline->run($member->id, new OutreachSendPlan(
            operationKey: $key,
            body: $body,
            source: AgencyProspectMessage::SOURCE_FOLLOWUP,
            purpose: AgencyProspectMessage::PURPOSE_FOLLOWUP,
            stageFrom: $member->stage->value,
            stageTo: $member->stage->value,
            scriptVersion: $script->version(),
            stepId: $step['id'],
        ), function (AgencyProspectCampaignMember $locked) use ($step): ?string {
            if ($locked->followup_sent_at !== null || $locked->followup_cancelled_at !== null) {
                return 'followup_closed';
            }

            // The delayed job was queued for a timer state that may have been
            // replaced by a later confirmed manual reply. Recheck the due time
            // under the SAME member lock as the actual send claim.
            if ($locked->followup_at === null || $locked->followup_at->isFuture()) {
                return 'followup_not_due';
            }

            $lockedSequence = OutreachSequence::forCampaign($locked->workspace, $locked->campaign);
            $currentStep = $lockedSequence->nextTimeStep($lockedSequence->sentIdsFor($locked));
            if (($currentStep['id'] ?? null) !== $step['id']) {
                return 'followup_step_changed';
            }

            return $this->prospectRepliedSinceLink($locked, $step['id']) ? 'prospect_replied' : null;
        });

        if ($result->skipReason === 'prospect_replied') {
            $this->cancel($member->id);
        }
    }

    /** A reply after the link went out (or any reply when the link time is unknown) ends the nudge. */
    private function prospectRepliedSinceLink(AgencyProspectCampaignMember $member, string $stepId = OutreachSequence::LEGACY_FOLLOWUP): bool
    {
        if ($member->last_inbound_at === null) {
            return false;
        }

        // The legacy follow-up waits on the booking link; a timed step waits on whatever we last sent.
        $since = $stepId === OutreachSequence::LEGACY_FOLLOWUP ? $member->booking_link_sent_at : $member->last_outbound_at;

        return $since === null || $member->last_inbound_at->greaterThan($since);
    }

    private function cancel(int $memberId): void
    {
        AgencyProspectCampaignMember::query()
            ->where('id', $memberId)
            ->whereNull('followup_sent_at')
            ->whereNull('followup_cancelled_at')
            ->update(['followup_cancelled_at' => now()]);
    }
}
