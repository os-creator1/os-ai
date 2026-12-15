<?php

namespace App\Library\Automation\Calling;

use App\Enums\Entitlement\PlatformFeature;
use App\Jobs\Automation\Calling\ExpireAutomationCallAttempt;
use App\Jobs\Automation\Calling\SendAutomationCallInvitePush;
use App\Library\Automation\Workflow\Contracts\NodeExecutionOutcome;
use App\Library\Automation\Workflow\Executors\InternalNotificationNodeExecutor;
use App\Library\Automation\Workflow\Runtime\BusinessSendWindow;
use App\Library\Messaging\E164Normalizer;
use App\Library\Mobile\MobileRecipients;
use App\Library\Usage\UsageWalletManager;
use App\Library\Voice\CallingAuthority;
use App\Library\Voice\CustomerCallPlacer;
use App\Library\Voice\CustomerCallRefusedException;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\AutomationCallAttempt;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepRun;
use App\Models\AutomationWorkflowNode;
use App\Models\Blacklists;
use App\Models\Business;
use App\Models\BusinessVoiceCall;
use App\Models\Contacts;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Call me, then call the lead" — the whole lifecycle, driven by jobs and callbacks (no worker ever waits for a person to pick up).
 *
 *   step runs        -> start(): one attempt row per execution + step, a privacy-safe push to the chosen staff member, a delayed expiry job.
 *                       NOTHING is dialled: a delivered push, an opened notification or a stale event can never reach the lead.
 *   staff taps accept-> accept(): first valid acceptance wins; every gate is re-checked; then the EXISTING staff-first call placer rings
 *                       that person's app audio leg (CustomerCallPlacer, channel 'browser').
 *   app audio answers-> the existing BrowserCallOrchestrator is about to dial the lead and asks mayDialLead() first: the attempt must
 *                       be accepted, the gates must still pass, and a conditional UPDATE lets exactly ONE caller claim the dial.
 *   provider events  -> callChanged() folds the call's state back into the attempt and, once it ends, into the workflow log and usage.
 */
final class AutomationCallCoordinator
{
    /** How long a staff member has to accept before the invitation lapses and the lead stays uncalled. */
    public static function inviteTtlSeconds(): int
    {
        return max(15, (int) config('messaging.voice.automation_call.invite_ttl_secs', 90));
    }

    public function __construct(
        private readonly MobileRecipients $recipients,
        private readonly CallingAuthority $authority,
        private readonly CustomerCallPlacer $placer,
        private readonly LocationAccessGuard $locations,
        private readonly InternalNotificationNodeExecutor $staff,
        private readonly UsageWalletManager $usage,
    ) {
    }

    // ---- step execution ------------------------------------------------------------------------------------------------------------

    public function start(AutomationWorkflowNode $node, AutomationEnrollment $enrollment, Business $business, Contacts $contact): NodeExecutionOutcome
    {
        $config = is_array($node->config) ? $node->config : [];
        $staffId = (int) ($config['staff_user_id'] ?? 0);
        $selector = (string) ($config['from_selector'] ?? '');
        $staff = $staffId > 0 ? User::query()->find($staffId) : null;

        if ($staff === null || $selector === '') {
            return NodeExecutionOutcome::skipped('call_config_invalid');
        }

        // ONE attempt per execution + step: a queue retry or a replayed trigger finds this row and never rings or dials again.
        $attempt = AutomationCallAttempt::query()->where('enrollment_id', $enrollment->id)->where('node_id', $node->id)->first();

        if ($attempt === null) {
            try {
                $attempt = AutomationCallAttempt::create([
                    'uid' => (string) Str::uuid(), 'business_id' => $business->id, 'enrollment_id' => $enrollment->id, 'node_id' => $node->id,
                    'contact_id' => $contact->id, 'staff_user_id' => $staff->id, 'from_selector' => $selector,
                    'status' => AutomationCallAttempt::RINGING_STAFF, 'invited_at' => now(), 'expires_at' => now()->addSeconds(self::inviteTtlSeconds()),
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                return NodeExecutionOutcome::succeeded('call_invite_already_sent');
            }
        } else {
            return NodeExecutionOutcome::succeeded('call_invite_already_sent');
        }

        $reason = $this->eligibility($business, $contact, $staff, $selector, (int) ($enrollment->business_location_id ?? 0) ?: null);

        if ($reason === null && $this->recipients->pushDevicesFor($staff)->isEmpty()) {
            $reason = 'no_mobile_device';
        }

        if ($reason !== null) {
            $this->finish($attempt, $reason === 'no_mobile_device' ? AutomationCallAttempt::STAFF_UNAVAILABLE : AutomationCallAttempt::LEAD_NOT_CALLED, $reason);

            return NodeExecutionOutcome::skipped('call_not_started_' . $reason);
        }

        $this->measure($business, $attempt, 'ring', 'call_app_ring', '1');
        SendAutomationCallInvitePush::dispatch($attempt->id);
        ExpireAutomationCallAttempt::dispatch($attempt->id)->delay($attempt->expires_at->copy()->addSeconds(2));

        return NodeExecutionOutcome::succeeded('call_invite_sent');
    }

    // ---- the gates ----------------------------------------------------------------------------------------------------------------

    /**
     * Every reason the lead must NOT be called, in one place; used when the step runs, when the staff member accepts and again just
     * before the lead is dialled. Null means every gate passes right now.
     */
    public function eligibility(Business $business, Contacts $contact, User $staff, string $selector, ?int $locationId = null): ?string
    {
        if ((int) $contact->business_id !== (int) $business->id) {
            return 'lead_not_found';
        }

        $roster = $this->staff->recipients($business, $locationId);

        if (! isset($roster[(int) $staff->id]) || ! $this->recipients->mayReceive($staff, $business)) {
            return 'staff_no_access';
        }

        if (! $this->authority->mayCall($staff, $business)) {
            return 'calling_not_permitted';
        }

        if ($contact->location_id !== null) {
            $location = $contact->location;

            if ($location === null || ! $this->locations->userCanAccessLocation((int) $staff->id, $location)) {
                return 'staff_no_access';
            }
        }

        if (E164Normalizer::normalize('+' . ltrim((string) $contact->phone, '+')) === null) {
            return 'lead_phone_invalid';
        }

        if (Blacklists::query()->where('business_id', $business->id)->where('number', $contact->phone)->exists()) {
            return 'lead_do_not_call';
        }

        if (! BusinessSendWindow::forBusiness($business, true)->isAllowed(now())) {
            return 'outside_calling_hours';
        }

        if (! collect($this->placer->callingChoices($business))->contains(fn (array $c): bool => hash_equals((string) $c['id'], $selector))) {
            return 'sender_unavailable';
        }

        return null;
    }

    public static function reasonText(?string $reason): string
    {
        return match ($reason) {
            'no_mobile_device' => 'No signed-in phone to ring.',
            'staff_no_access' => 'The staff member no longer has access.',
            'calling_not_permitted' => 'The staff member is not permitted to place calls.',
            'lead_phone_invalid' => 'The lead has no valid phone number.',
            'lead_do_not_call' => 'The lead is on the do-not-contact list.',
            'outside_calling_hours' => 'Outside your calling hours.',
            'sender_unavailable' => 'The chosen calling number is no longer available.',
            'lead_not_found', 'call_config_invalid' => 'The call is no longer set up correctly.',
            'timed_out' => 'Not answered in time.',
            'declined' => 'Declined.',
            default => (string) ($reason ?? ''),
        };
    }

    // ---- staff actions ------------------------------------------------------------------------------------------------------------

    /**
     * First valid acceptance wins. The same device repeating it gets the same call back; another device or person is refused.
     *
     * @return array{0: AutomationCallAttempt, 1: BusinessVoiceCall}
     *
     * @throws AutomationCallRefusedException
     */
    public function accept(AutomationCallAttempt $attempt, User $user, ?string $deviceKey): array
    {
        $business = Business::query()->find($attempt->business_id);
        $contact = Contacts::query()->find($attempt->contact_id);

        if ($business === null || $contact === null) {
            throw new AutomationCallRefusedException('not_found', 'Not found.', 404);
        }

        $refusal = null;
        $replayCall = null;

        DB::transaction(function () use ($attempt, $user, $deviceKey, $business, $contact, &$refusal, &$replayCall): void {
            $locked = AutomationCallAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();

            if ($locked === null || (int) $locked->staff_user_id !== (int) $user->id) {
                $refusal = ['not_found', 'Not found.', 404];

                return;
            }

            if ($locked->status !== AutomationCallAttempt::RINGING_STAFF) {
                $sameDevice = $locked->accepted_by_user_id !== null && (int) $locked->accepted_by_user_id === (int) $user->id
                    && ($locked->accepted_device ?? null) === $deviceKey;
                if ($sameDevice && $locked->voice_call_id !== null) {
                    $replayCall = BusinessVoiceCall::query()->find($locked->voice_call_id);

                    return;
                }
                // The SAME phone asking again while its first request is still setting the call up (its answer was lost or slow): not a
                // second claim and not a refusal of the person, just "still working". Another phone still loses (already_accepted below).
                if ($sameDevice && $locked->status === AutomationCallAttempt::ACCEPTING) {
                    $refusal = ['accept_in_progress', 'Your call is still being set up.', 409];

                    return;
                }

                $refusal = $locked->accepted_at !== null
                    ? ['already_accepted', 'This call was already accepted.', 409]
                    : ['invite_closed', 'This call request has ended.', 409];

                return;
            }

            if ($locked->expires_at->isPast()) {
                $this->finish($locked, AutomationCallAttempt::TIMED_OUT, 'timed_out');
                $refusal = ['invite_expired', 'This call request has expired.', 409];

                return;
            }

            $reason = $this->eligibility($business, $contact, $user, (string) $locked->from_selector, $this->enrollmentLocation($locked));

            if ($reason !== null) {
                $this->finish($locked, AutomationCallAttempt::LEAD_NOT_CALLED, $reason);
                $refusal = ['not_allowed', self::reasonText($reason), 422];

                return;
            }

            // The claim itself: only the first caller moves ringing_staff -> accepting.
            $claimed = AutomationCallAttempt::query()->whereKey($locked->id)->where('status', AutomationCallAttempt::RINGING_STAFF)->update([
                'status' => AutomationCallAttempt::ACCEPTING, 'accepted_by_user_id' => $user->id, 'accepted_at' => now(), 'accepted_device' => $deviceKey, 'updated_at' => now(),
            ]);

            if ($claimed !== 1) {
                $refusal = ['already_accepted', 'This call was already accepted.', 409];
            }
        });

        if ($replayCall !== null) {
            return [$attempt->refresh(), $replayCall];
        }

        if ($refusal !== null) {
            throw new AutomationCallRefusedException(...$refusal);
        }

        $placeStarted = microtime(true);
        try {
            // Leg 1 of 2, through the ordinary staff-first placer. It rings this person's app audio and dials the lead ONLY when that
            // audio leg answers (and mayDialLead() agrees). The idempotency key makes a repeat of this very call a replay.
            [$call] = $this->placer->place($business, $contact, (int) $user->id, 'autocall:' . $attempt->uid, 'browser', null, (string) $attempt->from_selector);
        } catch (CustomerCallRefusedException $e) {
            $unavailable = in_array($e->reason, ['browser_session_required', 'already_on_a_call'], true);
            $this->finish($attempt->refresh(), $unavailable ? AutomationCallAttempt::STAFF_UNAVAILABLE : AutomationCallAttempt::LEAD_NOT_CALLED, $e->reason);
            throw new AutomationCallRefusedException($e->reason, $e->getMessage(), $e->httpStatus);
        }

        $placeMs = (int) round((microtime(true) - $placeStarted) * 1000);
        if ($placeMs > 5000) {
            // The phone gives up on a request after its own timeout: a slow provider here is the first thing to look at.
            \Illuminate\Support\Facades\Log::warning('Automation call accept was slow', ['attempt_id' => $attempt->id, 'place_ms' => $placeMs]);
        }

        BusinessVoiceCall::query()->whereKey($call->id)->update(['automation_call_attempt_id' => $attempt->id]);
        AutomationCallAttempt::query()->whereKey($attempt->id)->where('status', AutomationCallAttempt::ACCEPTING)
            ->update(['status' => AutomationCallAttempt::STAFF_RINGING, 'voice_call_id' => $call->id, 'accepted_device' => $deviceKey, 'updated_at' => now()]);

        // The call may already have moved (an instant webhook): fold its real state in.
        $this->callChanged((int) $call->id);

        return [$attempt->refresh(), $call->refresh()];
    }

    public function decline(AutomationCallAttempt $attempt, User $user): AutomationCallAttempt
    {
        if ((int) $attempt->staff_user_id !== (int) $user->id) {
            throw new AutomationCallRefusedException('not_found', 'Not found.', 404);
        }

        // finish() is itself conditional on the attempt not being terminal, so a repeat decline is a no-op; an accepted one is never undone.
        if ($attempt->refresh()->status === AutomationCallAttempt::RINGING_STAFF) {
            $this->finish($attempt, AutomationCallAttempt::DECLINED, 'declined', null, null, AutomationCallAttempt::RINGING_STAFF);
        }

        return $attempt->refresh();
    }

    /** The invitation's delayed job: an unanswered invitation lapses and the lead stays uncalled. */
    public function expire(int $attemptId): void
    {
        $attempt = AutomationCallAttempt::query()->find($attemptId);

        if ($attempt !== null && $attempt->status === AutomationCallAttempt::RINGING_STAFF && $attempt->expires_at->lte(now())) {
            $this->finish($attempt, AutomationCallAttempt::TIMED_OUT, 'timed_out', null, null, AutomationCallAttempt::RINGING_STAFF);
        } elseif ($attempt !== null && $attempt->status === AutomationCallAttempt::ACCEPTING && $attempt->updated_at->lte(now()->subMinutes(2))) {
            // accept() claimed it and then never placed the call (the process died): record an outcome instead of leaving it open.
            $this->finish($attempt, AutomationCallAttempt::STAFF_UNAVAILABLE, 'staff_unreachable', null, null, AutomationCallAttempt::ACCEPTING);
        }
    }

    // ---- the call's side ------------------------------------------------------------------------------------------------------------

    /** Is this call one of ours (placed by accept())? */
    public static function attemptIdFor(BusinessVoiceCall $call): ?int
    {
        if ($call->automation_call_attempt_id !== null) {
            return (int) $call->automation_call_attempt_id;
        }

        if (is_string($call->idempotency_key) && str_starts_with($call->idempotency_key, 'autocall:')) {
            return AutomationCallAttempt::query()->where('uid', substr($call->idempotency_key, 9))->value('id');
        }

        return null;
    }

    /**
     * Called by the orchestrator when the staff app's audio leg has answered and it is about to dial the lead. True = dial; false =
     * do not (and the orchestrator fails the call and hangs up the staff leg). Exactly one caller can ever get true per attempt.
     */
    public function mayDialLead(BusinessVoiceCall $call): bool
    {
        $attemptId = self::attemptIdFor($call);

        if ($attemptId === null) {
            return true; // not an automation call: the ordinary staff-first call, unchanged
        }

        $attempt = AutomationCallAttempt::query()->find($attemptId);
        $business = $attempt === null ? null : Business::query()->find($attempt->business_id);
        $contact = $attempt === null ? null : Contacts::query()->find($attempt->contact_id);
        $staff = $attempt === null ? null : User::query()->find($attempt->accepted_by_user_id);

        if ($attempt === null || $business === null || $contact === null || $staff === null
            || ! in_array($attempt->status, [AutomationCallAttempt::ACCEPTING, AutomationCallAttempt::STAFF_RINGING, AutomationCallAttempt::STAFF_CONNECTED], true)
            || $attempt->accepted_at === null || $attempt->lead_dial_claimed_at !== null) {
            if ($attempt !== null && ! $attempt->isTerminal() && $attempt->lead_dial_claimed_at === null) {
                $this->finish($attempt, AutomationCallAttempt::LEAD_NOT_CALLED, 'not_accepted');
            }

            return false;
        }

        $reason = $this->eligibility($business, $contact, $staff, (string) $attempt->from_selector, $this->enrollmentLocation($attempt));

        if ($reason !== null) {
            $this->finish($attempt, AutomationCallAttempt::LEAD_NOT_CALLED, $reason);

            return false;
        }

        $claimed = AutomationCallAttempt::query()->whereKey($attempt->id)->whereNull('lead_dial_claimed_at')
            ->whereIn('status', [AutomationCallAttempt::ACCEPTING, AutomationCallAttempt::STAFF_RINGING, AutomationCallAttempt::STAFF_CONNECTED])
            ->update(['lead_dial_claimed_at' => now(), 'status' => AutomationCallAttempt::DIALING_LEAD, 'staff_connected_at' => $attempt->staff_connected_at ?? now(), 'updated_at' => now()]);

        if ($claimed === 1) {
            $this->measure($business, $attempt, 'dial', 'call_lead_dial', '1');
        }

        return $claimed === 1;
    }

    /** Fold the call's real state into its attempt. Idempotent; forward-only; safe to call on any event or replay. */
    public function callChanged(int $callId): void
    {
        $call = BusinessVoiceCall::query()->find($callId);
        $attemptId = $call === null ? null : self::attemptIdFor($call);
        $attempt = $attemptId === null ? null : AutomationCallAttempt::query()->find($attemptId);

        if ($call === null || $attempt === null || $attempt->isTerminal()) {
            return;
        }

        if ($attempt->voice_call_id === null) {
            AutomationCallAttempt::query()->whereKey($attempt->id)->update(['voice_call_id' => $call->id]);
        }

        $leadDialed = $attempt->lead_dial_claimed_at !== null;

        if ($call->status === BusinessVoiceCall::STATUS_ENDED) {
            if ($call->answered_at !== null) {
                $this->finish($attempt, AutomationCallAttempt::COMPLETED, 'connected', null, $call);
            } elseif ($leadDialed) {
                $cause = (string) ($call->hangup_cause ?? '');
                $this->finish($attempt, $call->hangup_cause === 'user_hangup' ? AutomationCallAttempt::STAFF_ENDED : AutomationCallAttempt::LEAD_UNREACHABLE,
                    $call->hangup_cause === 'user_hangup' ? 'staff_ended' : match (true) {
                        str_contains($cause, 'busy') => 'lead_busy',
                        str_contains($cause, 'no_answer'), str_contains($cause, 'timeout') => 'lead_no_answer',
                        default => 'lead_unreachable',
                    }, null, $call);
            } else {
                $this->finish($attempt, AutomationCallAttempt::STAFF_ENDED, 'staff_ended', null, $call);
            }

            return;
        }

        if ($call->status === BusinessVoiceCall::STATUS_FAILED) {
            $code = (string) $call->failure_code;
            $staffSide = in_array($code, ['browser_not_answered', 'browser_disconnected'], true);
            $this->finish($attempt, $staffSide ? ($leadDialed ? AutomationCallAttempt::STAFF_ENDED : AutomationCallAttempt::STAFF_UNAVAILABLE)
                : (in_array($code, ['contact_not_dialable', 'transport_changed', 'lead_not_dialable'], true) ? AutomationCallAttempt::LEAD_NOT_CALLED : AutomationCallAttempt::FAILED),
                $staffSide ? ($leadDialed ? 'staff_ended' : 'staff_did_not_connect') : ($code !== '' ? $code : 'call_failed'), null, $call);

            return;
        }

        if ($call->status === BusinessVoiceCall::STATUS_ANSWERED && $attempt->status !== AutomationCallAttempt::CONNECTED) {
            AutomationCallAttempt::query()->whereKey($attempt->id)->whereNotIn('status', AutomationCallAttempt::TERMINAL)
                ->update(['status' => AutomationCallAttempt::CONNECTED, 'lead_answered_at' => $call->answered_at ?? now(), 'updated_at' => now()]);
        }
    }

    // ---- outcome ------------------------------------------------------------------------------------------------------------------

    /** Close the attempt once (conditional on it not being terminal), then write the workflow log and the usage measurements. */
    public function finish(AutomationCallAttempt $attempt, string $status, string $outcome, ?string $detail = null, ?BusinessVoiceCall $call = null, ?string $onlyFrom = null): void
    {
        // $onlyFrom: decline/expiry may end an attempt only while it is still waiting for staff; a concurrent accept() that already claimed it wins.
        $moved = AutomationCallAttempt::query()->whereKey($attempt->id)->whereNotIn('status', AutomationCallAttempt::TERMINAL)
            ->when($onlyFrom !== null, fn ($q) => $q->where('status', $onlyFrom))->update([
            'status' => $status, 'outcome' => $outcome, 'outcome_detail' => $detail !== null ? Str::limit($detail, 191, '') : null,
            'finished_at' => now(), 'updated_at' => now(),
        ]);

        if ($moved !== 1) {
            return;
        }

        $attempt->refresh();

        try {
            $summary = match ($status) {
                AutomationCallAttempt::COMPLETED => 'Call connected: the lead answered and was bridged to the staff member.',
                AutomationCallAttempt::DECLINED => 'Staff declined the call. The lead was not called.',
                AutomationCallAttempt::TIMED_OUT => 'Staff did not accept in time. The lead was not called.',
                AutomationCallAttempt::STAFF_UNAVAILABLE => 'Staff could not be reached in the app (' . self::reasonText($outcome) . '). The lead was not called.',
                AutomationCallAttempt::STAFF_ENDED => 'The staff member ended the call.',
                AutomationCallAttempt::LEAD_UNREACHABLE => 'The lead did not connect (' . str_replace('_', ' ', $outcome) . '). Call back manually.',
                AutomationCallAttempt::LEAD_NOT_CALLED => 'The lead was not called: ' . self::reasonText($outcome),
                default => 'The call could not be completed.',
            };
            AutomationStepRun::query()->where('enrollment_id', $attempt->enrollment_id)->where('node_id', $attempt->node_id)
                ->update(['safe_result_summary' => Str::limit($summary, 250, '')]);

            $business = Business::query()->find($attempt->business_id);

            if ($business !== null) {
                $end = $attempt->finished_at ?? now();
                if ($attempt->staff_connected_at !== null) {
                    $this->measure($business, $attempt, 'audio', 'call_app_audio_seconds', (string) max(0, $attempt->staff_connected_at->diffInSeconds($end)));
                }
                if ($attempt->lead_dial_claimed_at !== null) {
                    $this->measure($business, $attempt, 'lead', 'call_lead_seconds', (string) max(0, (int) ($call?->duration_seconds ?? 0)));
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Recorded as quantity + unit through the existing measurement seam: three distinct kinds, never priced or labelled free here. */
    private function measure(Business $business, AutomationCallAttempt $attempt, string $phase, string $unit, string $quantity): void
    {
        try {
            $this->usage->recordMeasurement($business, PlatformFeature::Automations, $quantity, $unit, 'acall:' . $attempt->uid . ':' . $phase);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function enrollmentLocation(AutomationCallAttempt $attempt): ?int
    {
        $id = AutomationEnrollment::query()->whereKey($attempt->enrollment_id)->value('business_location_id');

        return $id === null ? null : (int) $id;
    }
}
