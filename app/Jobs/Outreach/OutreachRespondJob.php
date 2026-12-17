<?php

namespace App\Jobs\Outreach;

use App\Jobs\Base;
use App\Library\AgencyOutreach\OutreachClassification;
use App\Library\AgencyOutreach\OutreachDecision;
use App\Library\AgencyOutreach\OutreachDecisionDiagnostics;
use App\Library\AgencyOutreach\OutreachReplyIntentAi;
use App\Library\AgencyOutreach\OutreachEligibility;
use App\Library\AgencyOutreach\OutreachInboundGroup;
use App\Library\AgencyOutreach\OutreachInboundLedger;
use App\Library\AgencyOutreach\OutreachQuestionMatcher;
use App\Library\AgencyOutreach\OutreachUnansweredQuestions;
use App\Library\AgencyOutreach\OutreachReplyComposer;
use App\Library\AgencyOutreach\OutreachFaq;
use App\Library\AgencyOutreach\OutreachScheduler;
use App\Library\AgencyOutreach\OutreachScript;
use App\Library\AgencyOutreach\OutreachStopClassifier;
use App\Library\AgencyOutreach\OutreachSequence;
use App\Library\AgencyOutreach\OutreachSendPipeline;
use App\Library\AgencyOutreach\OutreachSendPlan;
use App\Library\AgencyOutreach\OutreachStageMachine;
use App\Library\AgencyOutreach\OutreachStepTone;
use App\Library\AgencyOutreach\OutreachStopService;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;

/**
 * The Outreach responder for ONE exact inbound message (contract §4/§5/§9/§13).
 * The old AgencyProspectingRespondJob is untouched and only ever serves `channel`
 * campaigns; this serves `managed` ones.
 *
 *   read    the member + inbound (the pair must belong to one Workspace, or nothing happens)
 *   decide  deterministic: stop class, question intent, then OutreachStageMachine
 *   write   an opt-out / rejection is applied and NOTHING is sent
 *   match   every question in the reply against the Agency's approved answers
 *           (OutreachQuestionMatcher): deterministic first, then at most ONE bounded model call
 *           that may only SELECT approved answer ids for what is left
 *   compose the approved answers in the prospect's order, then the exact stage message
 *           (or the answers alone when the prospect asked to hold the booking pitch);
 *           whatever stayed unanswered goes to the Unanswered questions queue, once
 *   send    through OutreachSendPipeline: member row lock, compare-and-set on the stage the
 *           decision was made from, eligibility re-check at send time (AI paused, campaign
 *           active, prospect active, Blacklists, owner already replied by hand ...), ledger
 *           claim under `outreach:reply:{inboundMessageId}`, canonical send, settle
 *
 * Consecutive messages: everything the prospect has sent that is still unanswered is read as ONE reply
 * (OutreachInboundGroup), oldest first. The responder of the NEWEST pending message owns the group and answers
 * once, under that message's reply key; an older message's job stands down without consuming it. Every row of
 * the group ends `handled` together, so the sequence advances at most one step per answered group.
 * A message that arrives while the answer is being sent leaves the group pending for its own responder.
 *
 * `$tries = 1` (Base): a second run for the same inbound finds the reply key claimed and
 * does nothing, which is what makes a redelivered event or a duplicated job harmless.
 * Whatever the outcome, the inbound row ends `handled`, with the reason when no reply went.
 */
class OutreachRespondJob extends Base
{
    public function __construct(
        private readonly int $campaignMemberId,
        private readonly int $inboundMessageId,
    ) {
    }

    public function handle(
        OutreachEligibility $eligibility,
        OutreachStopService $stops,
        OutreachReplyComposer $composer,
        OutreachSendPipeline $pipeline,
        OutreachInboundLedger $ledger,
        OutreachQuestionMatcher $matcher,
        OutreachUnansweredQuestions $unansweredQueue,
        OutreachScheduler $scheduler,
        OutreachReplyIntentAi $intentAi,
    ): void {
        $member = AgencyProspectCampaignMember::query()->where('id', $this->campaignMemberId)->first();

        if ($member === null) {
            return;
        }

        $inbound = AgencyProspectMessage::query()
            ->where('id', $this->inboundMessageId)
            ->where('campaign_member_id', $member->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)
            ->first();

        // The ids must bind to ONE real inbound message of the SAME Workspace as the member:
        // a forged or cross-Workspace pairing never replies to anyone.
        if ($inbound === null || (int) $inbound->workspace_id !== (int) $member->workspace_id) {
            return;
        }

        if ($inbound->status === OutreachInboundLedger::STATUS_HANDLED) {
            return;
        }

        // Not due yet: the delayed dispatch scheduled for the stored moment answers it. An early or
        // duplicate run changes nothing and never marks the message handled.
        if ($inbound->reply_due_at !== null && $inbound->reply_due_at->isFuture()) {
            return;
        }

        $replyKey = 'outreach:reply:' . $inbound->id;

        if (AgencyProspectMessage::query()->where('operation_key', $replyKey)->exists()) {
            return;
        }

        // An owner's manual reply ends the turn: messages it answered are retired, never folded into the next reply.
        $boundary = $this->manualReplyAt($member);

        if ($boundary !== null) {
            $answered = AgencyProspectMessage::query()
                ->where('campaign_member_id', $member->id)
                ->where('workspace_id', $member->workspace_id)
                ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)
                ->where('status', '!=', OutreachInboundLedger::STATUS_HANDLED)
                ->where('created_at', '<', $boundary)
                ->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            $ledger->markGroupHandled($answered, null, 'manual_reply_sent');

            if (in_array((int) $inbound->id, $answered, true)) {
                return;
            }
        }

        $group = OutreachInboundGroup::through($member->id, (int) $member->workspace_id, $inbound->id, $boundary);

        // A newer unanswered message exists: its own responder answers the whole group, this older one stands
        // down WITHOUT being consumed (a lost newer job is re-queued by outreach:recover-pending-replies).
        if ($group === null || OutreachInboundGroup::newerPendingExists($member->id, (int) $member->workspace_id, $inbound->id)) {
            return;
        }

        // Why each automated response was selected, skipped or held: content-free facts, logged once per inbound group.
        $diag = [
            'member_id' => (int) $member->id, 'inbound_id' => (int) $inbound->id, 'group_size' => count($group->ids()),
            'workspace_id' => (int) $member->workspace_id, 'campaign_id' => $member->campaign_id, 'stage' => $member->stage->value,
        ];
        $handled = function (?string $intent, ?string $reason) use ($ledger, $group, &$diag): void {
            $ledger->markGroupHandled($group->ids(), $intent, $reason);
            OutreachDecisionDiagnostics::log($diag + ['intent' => $intent, 'reason' => $reason]);
        };

        // Opener-only: the owner answers. A reply job queued before the mode was set (or by a redelivery)
        // stops here, before eligibility, classification, the answer matcher or any model call.
        if ($member->campaign?->isOpenerOnly()) {
            $handled(null, 'opener_only');

            return;
        }

        $eligible = $eligibility->check($member, true);

        if (! $eligible->ok()) {
            $handled(null, $eligible->reason);

            return;
        }

        $linkRepeatUsed = AgencyProspectMessage::query()
            ->where('campaign_member_id', $member->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('intent', 'link_resend')
            ->exists();

        $body = $group->body();
        $classification = $group->classification($linkRepeatUsed);
        $diag += ['stop' => $classification->stop, 'rejection_rule' => $classification->rejectionRule, 'uncertain_rejection' => $classification->uncertainRejection];

        // A call invitation that was accepted, or answered with a time, is a scheduling exchange: it is handled here, against
        // the Agency's real calendar, BEFORE FAQ matching, the unknown-question queue or another sales CTA. Anything that is
        // not a scheduling reply (null) continues below exactly as before. A stop (opt-out / rejection) is never scheduling.
        if ($classification->stop === OutreachStopClassifier::NONE) {
            $scheduled = $scheduler->handle($member, $group->asSchedulingInbound(), $eligible);
            $diag['scheduling'] = $scheduler->trace();

            if ($scheduled !== null) {
                $diag['action'] = 'scheduling';
                // A newer message arrived while the scheduling reply was prepared: its responder takes the group.
                if ($scheduled->reason === 'superseded_by_newer_inbound') {
                    return;
                }

                // The scheduling reply answers the newest message only. A request in an EARLIER message of the group
                // was not addressed by it, so it goes to the owner's Unanswered questions instead of vanishing.
                $unansweredQueue->record($member, $inbound, OutreachQuestionMatcher::requests($group->earlier()));
                $handled(OutreachScheduler::INTENT, $scheduled->reason);

                return;
            }
        }

        // A possible polite "no" that no rule settles never advances the pitch: the bounded classifier decides when the Agency
        // allows AI, otherwise (or when it cannot tell) the conversation is held for a person.
        if ($classification->stop === OutreachStopClassifier::NONE && $classification->uncertainRejection) {
            $read = OutreachScript::forWorkspace($eligible->workspace)->aiEnabled()
                ? $intentAi->classify($eligible->workspace, $body, $this->lastSentBody($member), (int) $inbound->id)
                : ['intent' => OutreachReplyIntentAi::UNCLEAR, 'status' => 'ai_disabled'];
            $diag['ai_intent'] = $read['intent'] . ':' . $read['status'];

            // A newer message arrived while the model ran: this verdict is about an older turn, so it must not stop or hold the
            // prospect. The newer responder reads the whole group, correction included.
            if (OutreachInboundGroup::supersededFor((int) $member->id, (int) $member->workspace_id, (int) $inbound->id)) {
                $handled(null, 'superseded_by_newer_inbound');

                return;
            }

            if ($read['intent'] === OutreachReplyIntentAi::REJECT) {
                $diag['action'] = 'rejected_by_ai';
                $stops->apply($member, false, $inbound->id);
                $handled('rejected', 'rejected');

                return;
            }

            if (! in_array($read['intent'], [OutreachReplyIntentAi::INTERESTED, OutreachReplyIntentAi::QUESTION], true)) {
                $diag['action'] = 'held_for_human';
                $unansweredQueue->record($member, $inbound, ['Needs a person (this reply may be a polite no): ' . mb_substr(trim($body), 0, 300)]);
                $handled('uncertain_reply', 'uncertain_reply_held');

                return;
            }
        }

        $sequence = OutreachSequence::forCampaign($eligible->workspace, $eligible->campaign);
        $faq = OutreachFaq::forWorkspace($eligible->workspace);
        $campaignId = $member->campaign_id === null ? null : (int) $member->campaign_id;
        $plan = $matcher->match($faq, $body, $campaignId);
        $decision = OutreachStageMachine::decide($member->stage, $classification, $sequence, $sequence->sentIdsFor($member), $plan->hasRequests());

        $diag += ['action' => $decision->action, 'step_id' => $decision->stepId, 'match' => $plan->hasAnswers() ? 'deterministic' : 'none', 'answer_ids' => $plan->orderedAnswerIds(), 'unresolved' => count($plan->unresolved)];

        if ($decision->stops()) {
            $stops->apply($member, $decision->action === OutreachDecision::OPT_OUT, $inbound->id);
            $handled($decision->action === OutreachDecision::OPT_OUT ? 'opt_out' : 'rejected', $decision->action === OutreachDecision::OPT_OUT ? 'opted_out' : 'rejected');

            return;
        }

        if (! $decision->sends()) {
            $handled($classification->intent, $decision->reason);

            return;
        }

        $lastOutbound = AgencyProspectMessage::query()
            ->where('campaign_member_id', $member->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('status', AgencyProspectMessage::STATUS_SENT)
            ->orderByDesc('id')
            ->value('body');

        // A plain "no" must not be answered with "Great!" or a booking pitch: hold it for the owner.
        if ($decision->action === OutreachDecision::SEND_STAGE
            && $decision->stepId !== null
            && $group->endsNegative()) {
            $stepBody = (string) ($sequence->find($decision->stepId)['body'] ?? '');

            if (OutreachStepTone::assumesYes($stepBody) || OutreachStepTone::isBookingPitch($stepBody)) {
                $handled($classification->intent, 'negative_reply_held');

                return;
            }
        }

        // The one bounded model call for the whole inbound, only for what deterministic matching
        // left and only when the Agency lets AI help. It can select approved ids, nothing else.
        if ($plan->unresolved === []) {
            $diag['ai'] = 'not_needed';
        } elseif ($faq->fallback() !== OutreachFaq::FALLBACK_AI) {
            $diag['ai'] = 'bypassed_fallback_' . $faq->fallback();
        } elseif (! OutreachScript::forWorkspace($eligible->workspace)->aiEnabled()) {
            $diag['ai'] = 'disabled';
        } else {
            $plan = $matcher->resolveWithAi($plan, $faq, $eligible->workspace, $body, $campaignId, (int) $inbound->id);
            $diag['ai'] = $plan->aiOutcome ?? 'no_match';
            $diag['match'] = $plan->usedAi ? 'ai' : $diag['match'];
            $diag['answer_ids'] = $plan->orderedAnswerIds();
            $diag['unresolved'] = count($plan->unresolved);
        }

        $composed = $composer->compose(
            $eligible->workspace,
            $eligible->prospect,
            $decision,
            $classification->intent,
            (int) $inbound->id,
            $lastOutbound === null ? null : (string) $lastOutbound,
            $sequence->deliveredByContent($member),
            $plan,
            $eligible->campaign,
            $body,
        );

        // Recorded once per (inbound, wording) whatever happens to the reply; teaching from the
        // queue changes future replies only and never texts this prospect.
        $unansweredQueue->record($member, $inbound, $composed->unanswered);

        if (! $composed->hasText()) {
            $handled($classification->intent, $composed->reason);

            return;
        }

        $result = $pipeline->run($member->id, new OutreachSendPlan(
            operationKey: $replyKey,
            body: (string) $composed->text,
            source: $composed->source,
            purpose: AgencyProspectMessage::PURPOSE_AI_REPLY,
            stageFrom: $decision->stageFrom,
            // A held booking pitch is not delivered: the stage stays and the step stays pending.
            stageTo: $composed->stepDeferred ? $decision->stageFrom : $decision->stageTo,
            intent: $decision->action === OutreachDecision::RESEND_LINK ? 'link_resend' : $classification->intent,
            scriptVersion: OutreachScript::forCampaign($eligible->workspace, $eligible->campaign)->version(),
            suppressAfterManualReply: true,
            stepId: $composed->stepDeferred ? null : $decision->stepId,
        ), fn () => OutreachInboundGroup::supersededFor($member->id, (int) $member->workspace_id, $inbound->id) ? 'superseded_by_newer_inbound' : null);

        // A message that arrived while this answer was being prepared: nothing was sent and nothing is consumed;
        // the newer message's responder answers the whole group, this one included.
        if (! $result->claimed() && $result->skipReason === 'superseded_by_newer_inbound') {
            return;
        }

        // 'already_claimed' means a concurrent run owns this reply: it is not a reason for silence.
        $deferred = in_array($result->send?->reason, [\App\Library\AgencyOutreach\OutreachSendBudget::REASON_RATE, \App\Library\AgencyOutreach\OutreachSendBudget::REASON_OPENER_CAP], true);
        $reason = $result->claimed()
            ? ($result->send?->isSent() || $deferred ? null : $result->send?->reason)
            : ($result->skipReason === 'already_claimed' ? null : $result->skipReason);

        $handled($classification->intent, $reason);
    }

    private function lastSentBody(AgencyProspectCampaignMember $member): ?string
    {
        $body = AgencyProspectMessage::query()
            ->where('campaign_member_id', $member->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('status', AgencyProspectMessage::STATUS_SENT)
            ->orderByDesc('id')
            ->value('body');

        return $body === null ? null : (string) $body;
    }

    /** When a person last answered this prospect by hand in Conversations (an automatic send never counts). */
    private function manualReplyAt(AgencyProspectCampaignMember $member): ?\Illuminate\Support\Carbon
    {
        if ($member->chat_box_id === null) {
            return null;
        }

        $at = \App\Models\ChatBoxMessage::query()
            ->where('box_id', $member->chat_box_id)
            ->where('direction', \App\Models\Reports::DIRECTION_OUTGOING)
            ->where('source', \App\Library\Conversations\ConversationHistoryWriter::SOURCE_CONVERSATIONS)
            ->max('created_at');

        return $at === null ? null : \Illuminate\Support\Carbon::parse($at);
    }
}
