<?php

namespace App\Library\AgencyOutreach;

use App\Enums\AgencyProspecting\AgencyProspectCampaignStatus;
use App\Enums\AgencyProspecting\AgencyProspectStage;
use App\Enums\AgencyProspecting\AgencyProspectStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Library\AgencyProspecting\AgencyProspectPhoneNormalizer;
use App\Library\Entitlement\EntitlementManager;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\Blacklists;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * May this member be texted AT THIS INSTANT? (contract §6). Every automatic send —
 * reply, follow-up, opener, resumed paused send — asks this under the member's row
 * lock, against freshly read rows, never against what was true when the job was queued.
 *
 * Returns the exact reason a send must not happen (recorded on the ledger), or the
 * loaded context when it may. Reasons, in the order they are checked:
 *
 *   member_missing / member_terminal   nothing to send to, or booked / rejected / opted out
 *   tenancy_mismatch                   member, campaign and prospect do not share one Workspace
 *   workspace_inactive, not_entitled   the Workspace may not use Outreach
 *   campaign_not_managed / _not_active only an ACTIVE `managed` campaign uses this engine
 *   prospect_not_active                stopped or booked
 *   no_business                        the Agency's own Business is not resolvable
 *   no_sending_number                  managed messaging has no usable number
 *   byo_*                              selected agency-owned Telnyx sender is unusable
 *   verification_incomplete            the number's messaging verification is not approved yet
 *   opted_out                          the number is on the Agency Business's Blacklists
 *   existing_client                    the number is an active Existing Client exclusion (commercial; STOP is separate)
 *   manual_hold                        AI is paused for this member (only when asked)
 */
final class OutreachEligibility
{
    public function __construct(private readonly EntitlementManager $entitlements)
    {
    }

    /**
     * @param  bool  $bookingConfirmation  the bot's own one-time "You're booked" confirmation: the only automatic send
     *                                     that may reach a prospect who is already Booked (everything else is refused)
     */
    public function check(?AgencyProspectCampaignMember $member, bool $requireAiActive = true, bool $bookingConfirmation = false): OutreachEligibilityResult
    {
        if ($member === null) {
            return OutreachEligibilityResult::refused('member_missing');
        }

        if ($member->isTerminal() && ! ($bookingConfirmation && $member->stage === AgencyProspectStage::Booked)) {
            return OutreachEligibilityResult::refused('member_terminal');
        }

        // Read fresh: a relation cached on a model passed in from a queue payload is stale.
        $campaign = AgencyProspectCampaign::query()->find($member->campaign_id);
        $prospect = AgencyProspect::query()->find($member->prospect_id);
        $workspace = Workspace::query()->find($member->workspace_id);

        if ($campaign === null || $prospect === null || $workspace === null
            || (int) $campaign->workspace_id !== (int) $member->workspace_id
            || (int) $prospect->workspace_id !== (int) $member->workspace_id) {
            return OutreachEligibilityResult::refused('tenancy_mismatch');
        }

        if (! $workspace->is_active) {
            return OutreachEligibilityResult::refused('workspace_inactive');
        }

        if (! $this->entitlements->decideForWorkspace($workspace, PlatformFeature::ProspectOutreach->value)->allowed) {
            return OutreachEligibilityResult::refused('not_entitled');
        }

        if (! $campaign->isManaged()) {
            return OutreachEligibilityResult::refused('campaign_not_managed');
        }

        if ($campaign->status !== AgencyProspectCampaignStatus::Active) {
            return OutreachEligibilityResult::refused('campaign_not_active');
        }

        if ($prospect->status !== AgencyProspectStatus::Active && ! ($bookingConfirmation && $prospect->status === AgencyProspectStatus::Booked)) {
            return OutreachEligibilityResult::refused('prospect_not_active');
        }

        $business = AgencyOutreachBusinessResolver::forWorkspace($workspace);

        if ($business === null) {
            return OutreachEligibilityResult::refused('no_business');
        }

        if (self::blacklisted($business, $prospect)) {
            return OutreachEligibilityResult::refused('opted_out');
        }

        // Existing Client: a workspace-wide commercial exclusion, read fresh on EVERY automatic send
        // (opener, reply, follow-up, deferred / resumed send). Not a STOP: it can be lifted by an
        // authorised owner, and lifting it never lifts a STOP (the checks above still refuse those).
        if (app(OutreachExistingClients::class)->blocksProspect($prospect)) {
            return OutreachEligibilityResult::refused(OutreachExistingClients::SKIPPED_REASON);
        }

        // A group-sourced member is a frozen recipient snapshot, not frozen
        // consent. The CRM contact may unsubscribe or be deleted after the
        // draft was built. Recheck before EVERY send, never only at import.
        if ($member->source_contact_id !== null) {
            $source = Contacts::query()
                ->whereKey($member->source_contact_id)
                ->where('business_id', $business->id)
                ->first();

            if ($source === null
                || $source->status !== Contacts::STATUS_SUBSCRIBE
                || AgencyProspectPhoneNormalizer::normalizeStored((string) $source->getRawOriginal('phone'), \App\Library\Contacts\ContactPhone::regionFor($business)) !== (string) $prospect->phone) {
                return OutreachEligibilityResult::refused('source_contact_unsubscribed_or_changed');
            }
        }

        // The transport is selected by the Agency's own Business. The same choice
        // is used in AgencyOutreachReadiness and OutreachMessageSender: a ready
        // agency-owned BYO Telnyx sender does NOT need a platform-managed number.
        // A selected but unusable BYO sender must fail closed, never fall back
        // to the platform-paid path.
        $byo = AgencyByoSender::selectedChannel($business);

        if ($byo !== null) {
            $readiness = AgencyByoSender::sendReadinessRecovering($byo);

            if (! $readiness['ok']) {
                return OutreachEligibilityResult::refused('byo_' . $readiness['code']);
            }
        } else {
            // Re-read managed messaging readiness at send time, including number,
            // carrier verification and assignment. This path is unchanged.
            $state = app(MessagingReadinessReader::class)->situation($business)['state'] ?? 'no_number';

            if ($state !== 'ready') {
                return OutreachEligibilityResult::refused($state === 'registration_required' ? 'verification_incomplete' : 'no_sending_number');
            }
        }

        if (OutreachSequence::forWorkspace($workspace)->paused()) {
            return OutreachEligibilityResult::refused('sequence_paused');
        }

        if ($requireAiActive && $member->isAiPaused()) {
            return OutreachEligibilityResult::refused('manual_hold');
        }

        // The FINAL dispatch-time check, read fresh (never cached) on EVERY automatic send, delayed or not, and last so that
        // a send already refused for a cheaper reason never pays for the lookup: a person who already holds a scheduled appointment on the
        // Agency's calendar is never sold to, even if the calendar event has not been processed yet (the pipeline then
        // persists the booking). Nothing is written here.
        if (! $bookingConfirmation && app(OutreachBookingDetector::class)->liveAppointmentFor($prospect, $business) !== null) {
            // Make the booking durable once any enclosing lock has been released; this check itself writes nothing.
            DB::afterCommit(static function () use ($prospect): void {
                try {
                    app(OutreachBookingDetector::class)->syncLive($prospect);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });

            return OutreachEligibilityResult::refused('prospect_booked');
        }

        return OutreachEligibilityResult::allowed($workspace, $campaign, $prospect, $business);
    }

    public static function blacklisted(Business $business, AgencyProspect $prospect): bool
    {
        $digits = preg_replace('/\D/', '', (string) $prospect->phone) ?? '';

        return $digits !== ''
            && Blacklists::query()->where('business_id', (int) $business->id)->where('number', $digits)->exists();
    }
}
