<?php

namespace App\Library\AgencyOutreach;

use App\Enums\AgencyProspecting\AgencyProspectStage;
use App\Enums\AgencyProspecting\AgencyProspectStatus;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Conversational call scheduling for ONE inbound campaign reply, run by OutreachRespondJob after
 * the eligibility / opt-out / stale-reply checks and BEFORE FAQ matching, the unknown-question
 * path or another sales CTA. It extends the existing responder: same member, same thread, same
 * campaign sender, same OutreachSendPipeline (so opt-out, pause, takeover and the one-reply-per-
 * inbound key all still apply), and the Agency's own booking calendar via OutreachCalendar.
 *
 * The exchange is a small state machine persisted on the member (`scheduling_state`):
 *
 *   (none) --accepted / named a time--> offered       an exact, real slot was offered
 *   offered --yes--> awaiting_email --email--> booked  (email asked at most once; reused if known)
 *   offered --yes, email known--------------> booked
 *   offered --a different time--> offered              the new proposal is checked directly
 *   offered --no--> asking --a time--> offered
 *   clarify_date / clarify_tz                          one short question when the answer changes the booking
 *
 * Returns null when the reply is not a scheduling reply, so every other path (approved answers,
 * unknown questions, the scripted sequence) behaves exactly as before.
 */
class OutreachScheduler
{
    public const INTENT = 'scheduling';

    /** How far ahead an alternative is searched, in days. */
    public const HORIZON_DAYS = 14;

    public function __construct(
        private readonly OutreachCalendar $calendar,
        private readonly OutreachEligibility $eligibility,
        private readonly OutreachSendPipeline $pipeline,
        private readonly OutreachConversationLinker $linker,
        private readonly OutreachUnansweredQuestions $unanswered,
        private readonly OutreachBookingDetector $bookings,
    ) {
    }

    /**
     * Content-free facts about the last handle() call (detected, calendar, availability, final), for the decision diagnostics.
     *
     * @var array<string, mixed>
     */
    private array $trace = [];

    /** The text last sent to this prospect, and whether the reply being handled names a day, a time or asks for one (not a bare "ok"). */
    private string $lastOutbound = '';

    private bool $explicitRequest = false;

    /** @return array<string, mixed> */
    public function trace(): array
    {
        return $this->trace;
    }

    public function handle(AgencyProspectCampaignMember $member, AgencyProspectMessage $inbound, OutreachEligibilityResult $eligible): ?OutreachSchedulingResult
    {
        $this->trace = ['detected' => false];
        $result = $this->run($member, $inbound, $eligible);
        $this->trace['final'] ??= $result === null ? 'not_scheduling' : ($result->reason ?? 'reply_sent');

        return $result;
    }

    private function run(AgencyProspectCampaignMember $member, AgencyProspectMessage $inbound, OutreachEligibilityResult $eligible): ?OutreachSchedulingResult
    {
        $member = $member->fresh() ?? $member;
        $state = is_array($member->scheduling_state) ? $member->scheduling_state : [];
        $phase = $state['phase'] ?? null;
        $body = (string) $inbound->body;

        if ($member->stage === AgencyProspectStage::Booked || $member->stage === AgencyProspectStage::StoppedOptOut) {
            return null;
        }

        $lastOutbound = AgencyProspectMessage::query()
            ->where('campaign_member_id', $member->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('status', AgencyProspectMessage::STATUS_SENT)
            ->orderByDesc('id')
            ->value('body');

        // Only a conversation in which the prospect was invited to a call (or is already scheduling one).
        if ($phase === null && ($lastOutbound === null || ! self::isCallInvitation((string) $lastOutbound)) && ! OutreachSchedulingParser::requestsCall($body)) {
            $this->trace['skipped'] = $lastOutbound === null ? 'no_outbound' : 'no_call_invitation_or_request';

            return null;
        }

        $script = OutreachScript::forCampaign($eligible->workspace, $eligible->campaign);
        $url = $script->calendarUrl();
        $at = $inbound->created_at instanceof Carbon ? $inbound->created_at : Carbon::now();
        $hint = OutreachAreaCodeZones::forPhone((string) $eligible->prospect->phone);
        $target = $this->calendar->resolve($eligible->workspace, $url);
        $locationZone = OutreachLocationZones::forProspect($eligible->prospect);
        $zoneGuess = (string) ($state['tz'] ?? $locationZone ?? $hint ?? $target?->timezone ?? config('app.timezone', 'UTC'));
        $request = OutreachSchedulingParser::parse($body, $at, $zoneGuess);
        $email = OutreachSchedulingParser::email($body);
        $this->lastOutbound = (string) $lastOutbound;
        $this->explicitRequest = $request->isProposal() || OutreachSchedulingParser::asksForTimes($body) || OutreachSchedulingParser::requestsCall($body);

        $strongFaq = in_array(OutreachIntentClassifier::classify($body), [
            OutreachIntentClassifier::PRICING, OutreachIntentClassifier::LOCATION, OutreachIntentClassifier::FOUND_YOU,
            OutreachIntentClassifier::WEBSITE, OutreachIntentClassifier::NAME, OutreachIntentClassifier::WHAT_WE_DO,
        ], true);

        if ($phase === null) {
            $proposal = $request->isProposal() && OutreachSchedulingParser::hasSchedulingCue($body);
            $asks = OutreachSchedulingParser::asksForTimes($body) || OutreachSchedulingParser::requestsCall($body);

            if (! ($proposal || $asks || OutreachSchedulingParser::isBareAcceptance($body)) || ($strongFaq && ! OutreachSchedulingParser::accepts($body) && ! $asks)) {
                $this->trace['skipped'] = 'not_a_scheduling_reply';

                return null;
            }

            $this->trace['detected'] = true;
            $this->trace['request'] = $request->kind;
        } elseif ($strongFaq && ! $request->isProposal() && $email === null && ! OutreachSchedulingParser::affirms($body)) {
            // A real question mid-scheduling still reaches the approved answers (the slot offer stays).
            return null;
        }

        // While a clarification is pending, "tomorrow" keeps meaning tomorrow RELATIVE TO THE ORIGINAL message, however late the answer comes.
        $originAt = in_array($phase, ['clarify_date', 'clarify_tz'], true) && isset($state['origin_at']) ? Carbon::parse((string) $state['origin_at']) : $at;

        $ctx = new class($member, $inbound, $eligible, $target, $at, $hint, $state, (int) ($state['rev'] ?? 0), $originAt) {
            public ?string $tz = null;

            public bool $certain = false;

            public function __construct(
                public AgencyProspectCampaignMember $member,
                public AgencyProspectMessage $inbound,
                public OutreachEligibilityResult $eligible,
                public ?OutreachCalendarTarget $target,
                public Carbon $at,
                public ?string $hint,
                public array $state,
                /** The scheduling-state revision this worker started from: every write is compare-and-set against it. */
                public int $baseRev,
                public Carbon $originAt,
            ) {
            }
        };

        if ($target === null) {
            return $this->unavailable($ctx, $url);
        }

        $this->trace['calendar'] = 'ok';

        // Zone, in order: what the prospect said, a zone we saved from their own answer, the business location already
        // on file (an unambiguous state), then the area-code HINT; the calendar's own zone is only a label fallback.
        if ($request->timezone !== null) {
            [$ctx->tz, $ctx->certain] = [$request->timezone, true];
        } elseif (($state['tz_certain'] ?? false) === true && isset($state['tz'])) {
            [$ctx->tz, $ctx->certain] = [(string) $state['tz'], true];
        } elseif ($locationZone !== null) {
            [$ctx->tz, $ctx->certain] = [$locationZone, true];
        } else {
            [$ctx->tz, $ctx->certain] = [$hint ?? $target->timezone, false];
        }

        try {
            return match ($phase) {
                'booked' => $this->sendBooked($ctx, $state),
                'offered' => $this->onOffered($ctx, $request, $email),
                'awaiting_email' => $this->onEmailReply($ctx, $request, $email),
                'clarify_date', 'clarify_tz' => $this->onClarification($ctx, $request),
                default => $this->propose($ctx, $request, $email),
            };
        } catch (\Throwable $exception) {
            report($exception);
            $this->trace['availability'] = 'error';

            return $this->surface($ctx, 'calendar_error', 'availability could not be checked');
        }
    }

    // ------------------------------------------------------------------ no calendar / cannot continue

    /**
     * The booking link does not resolve to a bookable calendar of this Agency. An accepted call is never dropped:
     *   - the scripted booking-link step still goes out next (OutreachRespondJob continues as before): nothing to add;
     *   - else the Agency's own booking link is sent once (a real, public page: no time is promised) and a person is flagged;
     *   - else (no link at all, or a calendar that exists but is not bookable) a person is flagged and the reason is recorded.
     */
    private function unavailable(object $ctx, ?string $url): ?OutreachSchedulingResult
    {
        $configured = $this->calendar->configured($ctx->eligible->workspace, $url);
        $this->trace['calendar'] = $this->calendar->diagnose($ctx->eligible->workspace, $url);

        if (! $configured && $this->scriptedLinkPending($ctx)) {
            $this->trace['final'] = 'scripted_link_flow';

            return null;
        }

        // The Agency's link is already in front of the prospect and they only said "ok": nothing to add, nobody to flag.
        $linkJustSent = $url !== null && $this->lastOutbound !== '' && str_contains($this->lastOutbound, rtrim($url, '/'));

        if ($linkJustSent && ! $this->explicitRequest) {
            $this->trace['final'] = 'link_already_sent';

            return null;
        }

        return $this->surface($ctx, 'calendar_unavailable', 'the scheduling calendar is not bookable right now', ! $configured && ! $linkJustSent);
    }

    /** Would the existing scripted sequence still send the calendar link for this very reply? */
    private function scriptedLinkPending(object $ctx): bool
    {
        $sequence = OutreachSequence::forCampaign($ctx->eligible->workspace, $ctx->eligible->campaign);
        $decision = OutreachStageMachine::decide($ctx->member->stage, OutreachClassification::of((string) $ctx->inbound->body), $sequence, $sequence->sentIdsFor($ctx->member), true);

        if ($decision->action === OutreachDecision::RESEND_LINK) {
            return true;
        }

        return $decision->action === OutreachDecision::SEND_STAGE
            && $decision->stepId !== null
            && OutreachSequence::stepHasCalendarLink($sequence->find($decision->stepId) ?? []);
    }

    // ------------------------------------------------------------------ phases

    private function propose(object $ctx, OutreachTimeRequest $request, ?string $email, ?string $note = null): OutreachSchedulingResult
    {
        if ($this->manualBooking($ctx)) {
            return new OutreachSchedulingResult('manual_booking');
        }

        $local = $ctx->originAt->copy()->setTimezone($ctx->tz);

        // "Tomorrow morning" a few minutes after midnight: the prospect may mean the morning that is about to start.
        if ($request->relative === 'tomorrow' && $local->hour < 4 && ! ($ctx->state['date_clarified'] ?? false)) {
            $today = $local->copy()->startOfDay();

            return $this->ask($ctx, 'clarify_date', sprintf(
                'Quick check: by "tomorrow" do you mean today, %s, or tomorrow, %s?',
                $today->format('l M j'), $today->copy()->addDay()->format('l M j')
            ), ['request' => $request->toArray(), 'date_clarified' => true] + $this->origin($ctx));
        }

        // An exact local time with no reliable zone at all (nothing stated, saved, on file or hinted by the number) would
        // be a guess in the calendar's zone: ask once. An area code alone is only a hint: ask once when it would put the
        // same wall-clock time at a different instant than the calendar's own zone.
        if (! $ctx->certain && ! ($ctx->state['tz_asked'] ?? false)) {
            $ask = $ctx->hint === null && $request->kind === OutreachTimeRequest::EXACT;

            if (! $ask && $ctx->hint !== null && $ctx->hint !== $ctx->target->timezone
                && in_array($request->kind, [OutreachTimeRequest::EXACT, OutreachTimeRequest::RANGE, OutreachTimeRequest::WINDOW], true)) {
                $probe = ($request->date ?? $local->toDateString()) . ' 12:00';
                $ask = Carbon::parse($probe, $ctx->hint)->utcOffset() !== Carbon::parse($probe, $ctx->target->timezone)->utcOffset();
            }

            if ($ask) {
                return $this->ask($ctx, 'clarify_tz', 'Quick check: what time zone are you in? I want to book the right time.', [
                    'request' => $request->toArray(), 'tz_asked' => true, 'date_clarified' => $ctx->state['date_clarified'] ?? false,
                ] + $this->origin($ctx) + (empty($ctx->state['date_selected']) ? [] : ['date_selected' => $ctx->state['date_selected']]));
            }
        }

        $found = $this->find($ctx, $request);

        if ($found === null) {
            // Nothing bookable within the horizon: a person has to look at it.
            return $this->surface($ctx, 'no_availability', 'no open slot in the next ' . self::HORIZON_DAYS . ' days');
        }

        [$slot, $kind] = $found;
        $label = $this->label($slot, $ctx->tz);
        $specific = $request->kind === OutreachTimeRequest::EXACT;

        $text = match (true) {
            $note === 'lost' => "Sorry, that time was just taken. I can do {$label} instead. Does that work?",
            $note === 'changed' => "Our calendar was just updated, so I checked it again. I can do {$label}. Does that work?",
            $kind === 'exact' => "{$label} works for me. Want me to book it?",
            $kind === 'alternative' => "Nothing is open then. The next opening I have is {$label}. Does that work?",
            $specific => "I'm not open at that exact time, but I can do {$label}. Does that work?",
            $request->kind === OutreachTimeRequest::NONE => "Great! How about {$label}? Does that work?",
            default => "I can do {$label}. Does that work?",
        };

        return $this->send($ctx, $text, $this->state($ctx, 'offered', [
            'slot' => ['start' => $slot->copy()->utc()->toIso8601ZuluString(), 'label' => $label, 'booking_type_id' => $ctx->target->bookingTypeId],
            'email' => $email ?? ($ctx->state['email'] ?? null),
        ]));
    }

    /**
     * The ORIGINAL inbound (timestamp and words) a clarification is about, kept so the answer can recalculate relative
     * dates from when the prospect actually wrote, in the zone they confirm.
     *
     * @return array<string, string>
     */
    private function origin(object $ctx): array
    {
        return [
            'origin_at' => (string) ($ctx->state['origin_at'] ?? $ctx->at->toIso8601String()),
            'origin_body' => (string) ($ctx->state['origin_body'] ?? $ctx->inbound->body),
        ];
    }

    private function onOffered(object $ctx, OutreachTimeRequest $request, ?string $email): ?OutreachSchedulingResult
    {
        $offered = Carbon::parse((string) ($ctx->state['slot']['start'] ?? ''))->utc();

        // A different time is a new proposal that needs its own yes ("9:30 won't work, but 10 would" checks 10).
        if ($request->isProposal() && ! $this->matches($request, $offered, $ctx->tz)) {
            return $this->propose($ctx, $request, $email);
        }

        // Only an affirmative agreement books. Naming the offered time again is not agreement ("No, 9:30 won't work").
        if (OutreachSchedulingParser::declines((string) $ctx->inbound->body)) {
            return $this->ask($ctx, 'asking', 'No problem. What day and time work best for you?', []);
        }

        if (OutreachSchedulingParser::affirms((string) $ctx->inbound->body)) {
            return $this->confirm($ctx, $email);
        }

        // Unclear: leave the offer standing and let the normal answers handle whatever this is.
        return $this->hold($ctx);
    }

    private function onEmailReply(object $ctx, OutreachTimeRequest $request, ?string $email): OutreachSchedulingResult
    {
        $offered = Carbon::parse((string) ($ctx->state['slot']['start'] ?? ''))->utc();

        // The time changed along with (or instead of) the email: check the new proposal, keep any email given.
        if ($request->isProposal() && ! $this->matches($request, $offered, $ctx->tz)) {
            return $this->propose($ctx, $request, $email);
        }

        if (OutreachSchedulingParser::declines((string) $ctx->inbound->body)) {
            return $this->ask($ctx, 'asking', 'No problem. What day and time work best for you?', []);
        }

        if ($email === null) {
            return $this->surface($ctx, 'email_needed', 'the invite email was not provided');
        }

        return $this->book($ctx, $email);
    }

    private function onClarification(object $ctx, OutreachTimeRequest $reply): OutreachSchedulingResult
    {
        $pending = OutreachTimeRequest::fromArray((array) ($ctx->state['request'] ?? []));
        $text = OutreachIntentClassifier::normalise((string) $ctx->inbound->body);
        $local = $ctx->originAt->copy()->setTimezone($ctx->tz)->startOfDay();

        if (($ctx->state['phase'] ?? null) === 'clarify_date') {
            if (preg_match('/\b(today|this morning|later today|tonight)\b/', $text) === 1) {
                $pending = $pending->withDate($local->toDateString(), 'today');
            } elseif (preg_match('/\b(tomorrow|next)\b/', $text) === 1) {
                $pending = $pending->withDate($local->copy()->addDay()->toDateString(), 'today');
            } elseif ($reply->date !== null) {
                $pending = $pending->withDate($reply->date, null);
            } else {
                return $this->surface($ctx, 'date_unclear', 'the day was not clear');
            }
        } else {
            $zone = $reply->timezone;

            if ($zone === null) {
                return $this->surface($ctx, 'timezone_unclear', 'the time zone was not clear');
            }

            [$ctx->tz, $ctx->certain] = [$zone, true];

            // Recalculate "tomorrow" / "Monday" from the ORIGINAL message's timestamp in the confirmed zone: the guess made
            // before the zone was known may have landed on the wrong local date.
            if (isset($ctx->state['origin_body'], $ctx->state['origin_at'])) {
                $pending = OutreachSchedulingParser::parse((string) $ctx->state['origin_body'], Carbon::parse((string) $ctx->state['origin_at']), $zone);

                // A calendar date the prospect explicitly selected ("this morning") is not a relative guess any more:
                // it stays that date; only the zone can still move the wall-clock time.
                if (! empty($ctx->state['date_selected'])) {
                    $pending = $pending->withDate((string) $ctx->state['date_selected'], 'today');
                }
            }
        }

        // `relative` is cleared above for a resolved date, so the same ambiguity is never asked twice.
        $ctx->state['tz'] = $ctx->tz;
        $ctx->state['tz_certain'] = $ctx->certain;

        if (($ctx->state['phase'] ?? null) === 'clarify_date') {
            $ctx->state['date_selected'] = $pending->date;
        }

        return $this->propose($ctx, $pending, OutreachSchedulingParser::email((string) $ctx->inbound->body));
    }

    private function confirm(object $ctx, ?string $email): OutreachSchedulingResult
    {
        $email ??= ($ctx->state['email'] ?? null) ?: ($ctx->eligible->prospect->email ?: null);

        if ($email === null || $email === '') {
            if ($ctx->state['email_asked'] ?? false) {
                return $this->surface($ctx, 'email_needed', 'the invite email was not provided');
            }

            return $this->ask($ctx, 'awaiting_email', 'Perfect. What is the best email for the invite?', ['email_asked' => true, 'slot' => $ctx->state['slot']]);
        }

        return $this->book($ctx, (string) $email);
    }

    private function book(object $ctx, string $email): OutreachSchedulingResult
    {
        $member = $ctx->member;
        $slot = $ctx->state['slot'] ?? null;

        if (! is_array($slot) || ! isset($slot['start'])) {
            return $this->surface($ctx, 'slot_missing', 'the offered slot was not saved');
        }

        // Immediately before the write: still eligible, still no person has taken over, still no manual booking.
        $fresh = $this->eligibility->check($member->fresh(), true);

        if (! $fresh->ok()) {
            return new OutreachSchedulingResult($fresh->reason);
        }

        if ($this->linker->ownerRepliedAfterLatestInbound($fresh->business, $fresh->prospect)) {
            return new OutreachSchedulingResult('manual_reply_sent');
        }

        if ($this->manualBooking($ctx)) {
            return new OutreachSchedulingResult('manual_booking');
        }

        $start = Carbon::parse((string) $slot['start'])->utc();

        // The yes was given to a slot on ONE booking type. If the campaign's calendar changed since, never book the
        // replacement on the old yes: check the same request on the current calendar and ask again.
        if ((int) ($slot['booking_type_id'] ?? 0) !== $ctx->target->bookingTypeId) {
            return $this->propose($ctx, $this->sameTimeRequest($start, $ctx->tz), $email, 'changed');
        }

        if ($ctx->eligible->prospect->email !== $email) {
            AgencyProspect::query()->whereKey($ctx->eligible->prospect->id)->update(['email' => $email]);
        }

        // Revalidate through the same slot source the offer came from, then again under the engine's own locks.
        $stillOpen = collect($this->calendar->slotsForDay($ctx->eligible->workspace, $ctx->target, $start->copy()->setTimezone($ctx->tz)->toDateString(), $ctx->tz))
            ->contains(fn (Carbon $open): bool => $open->equalTo($start));

        $appointment = null;
        $stale = false;

        if ($stillOpen) {
            try {
                $appointment = $this->calendar->book($ctx->eligible->workspace, $ctx->target, $start, $ctx->eligible->prospect, $email, function (string $uid) use ($member, $slot, $ctx, $email): void {
                    $locked = AgencyProspectCampaignMember::query()->whereKey($member->id)->lockForUpdate()->first();

                    if ($locked === null) {
                        throw new OutreachAlreadyBookedException('member_removed');
                    }

                    $current = is_array($locked->scheduling_state) ? $locked->scheduling_state : [];

                    if (($current['phase'] ?? null) === 'booked') {
                        throw new OutreachAlreadyBookedException('already_booked');
                    }

                    // The offer this yes confirmed must be exactly what is stored NOW: a newer offer, a clarification or a
                    // different slot / booking type published while this worker ran rolls the appointment back.
                    if ((int) ($current['rev'] ?? 0) !== $ctx->baseRev
                        || ($current['slot']['start'] ?? null) !== ($slot['start'] ?? null)
                        || (int) ($current['slot']['booking_type_id'] ?? 0) !== (int) ($slot['booking_type_id'] ?? -1)) {
                        throw new OutreachStaleSchedulingStateException('offer_changed');
                    }

                    // Same transaction as the appointment: the agreed slot and the booking can never disagree.
                    $locked->update([
                        'scheduling_state' => $this->mergeState($ctx, 'booked', ['slot' => $slot, 'email' => $email, 'appointment_uid' => $uid]),
                        'followup_cancelled_at' => $locked->followup_cancelled_at ?? now(),
                    ]);
                });
            } catch (OutreachAlreadyBookedException) {
                $appointment = null;
            } catch (OutreachStaleSchedulingStateException) {
                $stale = true;
            } catch (OutreachSlotUnavailableException) {
                $appointment = null;
            }
        }

        $current = $member->fresh();
        $state = is_array($current?->scheduling_state) ? $current->scheduling_state : [];

        if (($state['phase'] ?? null) === 'booked') {
            // Ours, or a concurrent duplicate's: either way exactly one appointment exists.
            $ctx->member = $current;

            return $this->sendBooked($ctx, $state);
        }

        // A newer operation owns the conversation now: this older worker publishes nothing and says nothing.
        if ($stale) {
            return new OutreachSchedulingResult('stale_scheduling_state');
        }

        // Someone took it: offer a fresh slot near the original request and wait for a fresh yes.
        return $this->propose($ctx, $this->sameTimeRequest($start, $ctx->tz), $email, 'lost');
    }

    private function sameTimeRequest(Carbon $start, string $tz): OutreachTimeRequest
    {
        $local = $start->copy()->setTimezone($tz);
        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');

        return new OutreachTimeRequest(OutreachTimeRequest::EXACT, $local->toDateString(), $minute, $minute);
    }

    /** @param  array<string, mixed>  $state */
    private function sendBooked(object $ctx, array $state): OutreachSchedulingResult
    {
        $uid = (string) ($state['appointment_uid'] ?? '');
        $slot = Carbon::parse((string) ($state['slot']['start'] ?? 'now'))->utc();
        $label = $this->label($slot, (string) ($state['tz'] ?? $ctx->tz));
        $where = trim((string) $ctx->target->where);
        $text = "You're booked for {$label}. A calendar invite is on its way to " . ($state['email'] ?? 'your email') . '.'
            . ($where !== '' ? " Where: {$where}." : '');

        $member = $ctx->member->fresh() ?? $ctx->member;
        $result = $this->pipeline->run($member->id, new OutreachSendPlan(
            operationKey: 'outreach:booked:' . $uid,
            body: $text,
            source: AgencyProspectMessage::SOURCE_DETERMINISTIC,
            purpose: AgencyProspectMessage::PURPOSE_AI_REPLY,
            stageFrom: $member->stage->value,
            stageTo: AgencyProspectStage::Booked->value,
            intent: self::INTENT,
            scriptVersion: OutreachScript::forCampaign($ctx->eligible->workspace, $ctx->eligible->campaign)->version(),
            suppressAfterManualReply: false,
            // The booking detector may already have marked this prospect Booked: this is the one text that still goes out.
            bookingConfirmation: true,
        ));

        // "Booked" is only ever said after the appointment exists; the sales sequence ends with this message.
        if ($result->send?->isSent()) {
            // The detector normally stamped the booking when the appointment was created; this only fills a gap and
            // never moves a first booking time or reverses an opt-out.
            AgencyProspect::query()->whereKey($ctx->eligible->prospect->id)->where('status', AgencyProspectStatus::Active->value)->update(['status' => AgencyProspectStatus::Booked->value]);
            AgencyProspect::query()->whereKey($ctx->eligible->prospect->id)->whereNull('booked_at')->update(['booked_at' => now()]);
        }

        return new OutreachSchedulingResult($this->reason($result));
    }

    // ------------------------------------------------------------------ availability

    /**
     * The slot to offer and how it relates to the request: 'exact' (asked time is open), 'window' (earliest real slot in
     * what was asked), 'alternative' (nothing fits; the next real one within the horizon). Null when nothing is bookable.
     *
     * @return array{0: Carbon, 1: string}|null
     */
    private function find(object $ctx, OutreachTimeRequest $request): ?array
    {
        $tz = $ctx->tz;
        $now = Carbon::now('UTC');
        $today = $ctx->originAt->copy()->setTimezone($tz)->startOfDay();
        $first = $request->date !== null && $request->date > $today->toDateString() ? Carbon::parse($request->date, $tz)->startOfDay() : $today;
        $cache = [];
        $day = function (string $date) use ($ctx, $tz, $now, &$cache): array {
            return $cache[$date] ??= array_values(array_filter(
                $this->calendar->slotsForDay($ctx->eligible->workspace, $ctx->target, $date, $tz),
                static fn (Carbon $slot): bool => $slot->greaterThan($now),
            ));
        };
        $minute = static fn (Carbon $slot): int => (int) $slot->copy()->setTimezone($tz)->format('G') * 60 + (int) $slot->copy()->setTimezone($tz)->format('i');
        $scan = function (callable $accept) use ($first, $day): ?Carbon {
            for ($i = 0; $i <= self::HORIZON_DAYS; $i++) {
                foreach ($day($first->copy()->addDays($i)->toDateString()) as $slot) {
                    if ($accept($slot)) {
                        return $slot;
                    }
                }
            }

            return null;
        };

        // The requested date has to be today or later; a past date is treated as "no day named".
        $requested = $request->date !== null && $request->date >= $today->toDateString() ? $request->date : null;

        if ($request->kind === OutreachTimeRequest::EXACT && $requested !== null) {
            $want = $this->instant($requested, (int) $request->from, $tz);

            if ($want !== null) {
                $slots = $day($requested);

                foreach ($slots as $slot) {
                    if ($slot->equalTo($want)) {
                        return [$slot, 'exact'];
                    }
                }

                [$lo, $hi] = $this->part((int) $request->from);

                foreach ($slots as $slot) {
                    if ($slot->greaterThan($want) && $minute($slot) >= $lo && $minute($slot) < $hi) {
                        return [$slot, 'window'];
                    }
                }

                foreach ($slots as $slot) {
                    if ($minute($slot) >= $lo && $minute($slot) < $hi) {
                        return [$slot, 'window'];
                    }
                }

                $next = $scan(static fn (Carbon $slot): bool => $slot->greaterThan($want));

                return $next === null ? null : [$next, 'alternative'];
            }

            // The wall-clock time does not exist (DST gap) or is ambiguous: treat it as "from then on".
            $request = new OutreachTimeRequest(OutreachTimeRequest::RANGE, $requested, $request->from, 1440, $request->relative, $request->timezone);
        }

        if ($request->kind === OutreachTimeRequest::EXACT) {
            // No day named ("9:30 works"): the next day that has that time, else the earliest at/after that time of day.
            $from = (int) $request->from;
            $hit = $scan(static fn (Carbon $slot): bool => $minute($slot) === $from) ?? $scan(static fn (Carbon $slot): bool => $minute($slot) >= $from);

            return $hit === null ? null : [$hit, $hit !== null && $minute($hit) === $from ? 'exact' : 'window'];
        }

        if ($request->kind === OutreachTimeRequest::NONE || ($request->kind === OutreachTimeRequest::DAY && $requested === null)) {
            $hit = $scan(static fn (): bool => true);

            return $hit === null ? null : [$hit, 'window'];
        }

        $lo = $request->from ?? 0;
        $hi = $request->to ?? 1440;
        $fits = static fn (Carbon $slot): bool => $request->kind === OutreachTimeRequest::DAY || ($minute($slot) >= $lo && $minute($slot) < $hi);

        if ($requested === null) {
            $hit = $scan($fits);

            return $hit === null ? null : [$hit, 'window'];
        }

        foreach ($day($requested) as $slot) {
            if ($fits($slot)) {
                return [$slot, 'window'];
            }
        }

        $after = Carbon::parse($requested, $tz)->endOfDay();
        $hit = $scan(static fn (Carbon $slot): bool => $slot->greaterThan($after) && $fits($slot))
            ?? $scan(static fn (Carbon $slot): bool => $slot->greaterThan($after));

        return $hit === null ? null : [$hit, 'alternative'];
    }

    /** Does the prospect's reply name (or accept) exactly this offered slot? */
    private function matches(OutreachTimeRequest $request, Carbon $offered, string $tz): bool
    {
        $local = $offered->copy()->setTimezone($tz);
        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');

        if ($request->date !== null && $request->date !== $local->toDateString()) {
            return false;
        }

        return match ($request->kind) {
            OutreachTimeRequest::EXACT => $minute === $request->from,
            OutreachTimeRequest::RANGE, OutreachTimeRequest::WINDOW => $minute >= (int) $request->from && $minute < (int) $request->to,
            default => true,
        };
    }

    /** The UTC instant a prospect-local wall-clock time names, or null when it names none or two (DST). */
    private function instant(string $date, int $minute, string $tz): ?Carbon
    {
        $label = sprintf('%s %02d:%02d', $date, intdiv($minute, 60), $minute % 60);
        $local = Carbon::createFromFormat('!Y-m-d H:i', $label, $tz);

        if ($local === false || $local->format('Y-m-d H:i') !== $label) {
            return null;
        }

        $instant = $local->copy()->utc();

        foreach ([-3600, 3600] as $shift) {
            if ($instant->copy()->addSeconds($shift)->setTimezone($tz)->format('Y-m-d H:i') === $label) {
                return null;
            }
        }

        return $instant;
    }

    /** @return array{0: int, 1: int} the part of the day (morning / afternoon / evening) a time falls in */
    private function part(int $minute): array
    {
        foreach ([OutreachSchedulingParser::MORNING, OutreachSchedulingParser::AFTERNOON, OutreachSchedulingParser::EVENING] as $part) {
            if ($minute >= $part[0] && $minute < $part[1]) {
                return $part;
            }
        }

        return [$minute, 1440];
    }

    private function label(Carbon $slot, string $tz): string
    {
        return $slot->copy()->setTimezone($tz)->format('l, M j \a\t g:i A T');
    }

    // ------------------------------------------------------------------ state + sending

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function mergeState(object $ctx, string $phase, array $extra): array
    {
        return array_replace(array_filter([
            'phase' => $phase,
            'rev' => $ctx->baseRev + 1,
            'tz' => $ctx->tz,
            'tz_certain' => $ctx->certain,
            'tz_asked' => $ctx->state['tz_asked'] ?? null,
            'date_clarified' => $ctx->state['date_clarified'] ?? null,
            'email_asked' => $ctx->state['email_asked'] ?? null,
            'email' => $ctx->state['email'] ?? null,
            'slot' => $ctx->state['slot'] ?? null,
            'appointment_uid' => $ctx->state['appointment_uid'] ?? null,
        ] + ['inbound_id' => (int) $ctx->inbound->id], static fn ($value): bool => $value !== null), $extra);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function state(object $ctx, string $phase, array $extra): array
    {
        return array_replace($this->mergeState($ctx, $phase, []), $extra, ['phase' => $phase]);
    }

    /** @param  array<string, mixed>  $extra */
    private function ask(object $ctx, string $phase, string $text, array $extra): OutreachSchedulingResult
    {
        return $this->send($ctx, $text, $this->state($ctx, $phase, $extra));
    }

    /**
     * Persist the state, send the reply through the one send pipeline, and put the state back if the reply was refused
     * (so an offer the prospect never received is never "awaiting confirmation").
     *
     * @param  array<string, mixed>  $newState
     */
    private function send(object $ctx, string $text, array $newState, ?int $stageTo = null): OutreachSchedulingResult
    {
        $member = $ctx->member->fresh() ?? $ctx->member;
        $previous = $member->scheduling_state;

        // Compare-and-set against the revision this worker read: an older worker can never publish over a newer offer.
        $published = DB::transaction(function () use ($member, $ctx, $newState): bool {
            $locked = AgencyProspectCampaignMember::query()->whereKey($member->id)->lockForUpdate()->first();

            if ($locked === null || (int) (($locked->scheduling_state ?? [])['rev'] ?? 0) !== $ctx->baseRev) {
                return false;
            }

            $locked->update(['scheduling_state' => $newState, 'followup_cancelled_at' => $locked->followup_cancelled_at ?? now()]);

            return true;
        });

        if (! $published) {
            return new OutreachSchedulingResult('stale_scheduling_state');
        }

        $result = $this->pipeline->run($member->id, new OutreachSendPlan(
            operationKey: 'outreach:reply:' . $ctx->inbound->id,
            body: $text,
            source: AgencyProspectMessage::SOURCE_DETERMINISTIC,
            purpose: AgencyProspectMessage::PURPOSE_AI_REPLY,
            stageFrom: $member->stage->value,
            stageTo: $stageTo ?? AgencyProspectStage::SchedulingConfirmation->value,
            intent: self::INTENT,
            scriptVersion: OutreachScript::forCampaign($ctx->eligible->workspace, $ctx->eligible->campaign)->version(),
            suppressAfterManualReply: true,
        ), fn () => OutreachInboundGroup::supersededFor((int) $member->id, (int) $member->workspace_id, (int) $ctx->inbound->id) ? 'superseded_by_newer_inbound' : null);

        $reason = $this->reason($result);

        if ($reason !== null) {
            $this->restoreState((int) $member->id, (int) $newState['rev'], $previous);
        }

        return new OutreachSchedulingResult($reason);
    }

    /**
     * Put the prior business state back after a failed send, but ONLY while our own offer is still the stored one, and
     * with a revision that keeps INCREASING: a worker that read an earlier revision stays stale even though the business
     * content it saw has returned. Nothing a stale worker holds can match the restored revision.
     *
     * @param  array<string, mixed>|null  $previous
     */
    public function restoreState(int $memberId, int $publishedRev, ?array $previous): void
    {
        DB::transaction(function () use ($memberId, $publishedRev, $previous): void {
            $locked = AgencyProspectCampaignMember::query()->whereKey($memberId)->lockForUpdate()->first();

            if ($locked === null || (int) (($locked->scheduling_state ?? [])['rev'] ?? 0) !== $publishedRev) {
                return;
            }

            // No prior exchange: a phase-less marker that only carries the revision forward.
            $locked->update(['scheduling_state' => array_replace($previous ?? [], ['rev' => $publishedRev + 1])]);
        });
    }

    private function reason(OutreachPipelineResult $result): ?string
    {
        $deferred = in_array($result->send?->reason, [OutreachSendBudget::REASON_RATE, OutreachSendBudget::REASON_OPENER_CAP], true);

        return $result->claimed()
            ? ($result->send?->isSent() || $deferred ? null : $result->send?->reason)
            : ($result->skipReason === 'already_claimed' ? null : $result->skipReason);
    }

    /** The reply was understood as neither a time nor a yes: the standing offer stays and nothing is sent here. */
    private function hold(object $ctx): ?OutreachSchedulingResult
    {
        return null;
    }

    /**
     * The scheduling exchange cannot continue on its own (no calendar, no availability, no email, a calendar error):
     * nothing is promised to the prospect, the inbound goes to the Unanswered queue for the assigned owner, and the
     * conversation stays open and actionable (AI replies resume on the next message; the owner can reply by hand).
     */
    private function surface(object $ctx, string $reason, string $why, bool $allowLink = true): OutreachSchedulingResult
    {
        $this->unanswered->record($ctx->member, $ctx->inbound, ['Call time needs a person (' . $why . '): ' . mb_substr(trim((string) $ctx->inbound->body), 0, 300)]);
        $this->trace['surfaced'] = $reason;

        // An interested prospect never gets silence. Once per conversation they get EITHER the Agency's own booking link
        // (a real public page; no time is promised) OR an honest hand-off; every later message only flags the person again.
        if (($ctx->state['fallback_sent'] ?? false) === true) {
            return new OutreachSchedulingResult($reason);
        }

        $url = $allowLink && $reason !== 'no_availability'
            ? OutreachScript::forCampaign($ctx->eligible->workspace, $ctx->eligible->campaign)->calendarUrl()
            : null;
        $text = $url !== null
            ? "Happy to set that up. You can pick a time that works for you here: {$url}"
            : "Thanks, I couldn't pull up open times just now, so I've passed this to a teammate who will follow up with you personally.";

        $state = array_replace(is_array($ctx->state) ? $ctx->state : [], ['fallback_sent' => true, 'fallback_reason' => $reason, 'rev' => $ctx->baseRev + 1, 'inbound_id' => (int) $ctx->inbound->id]);
        $sent = $this->send($ctx, $text, $state, (int) $ctx->member->stage->value);
        $this->trace['final'] = $sent->reason === null ? 'fallback_' . ($url !== null ? 'link' : 'handoff') . '_sent' : $sent->reason;

        // The recorded reason stays the CAUSE (calendar_error, no_availability ...); what was sent instead is in the trace.
        return new OutreachSchedulingResult($sent->reason ?? $reason);
    }

    /** A person already booked this prospect on the Agency calendar: the sales sequence is over and nothing is sent. */
    private function manualBooking(object $ctx): bool
    {
        if (! $this->calendar->hasUpcomingAppointment($ctx->target, $ctx->eligible->prospect)) {
            return false;
        }

        // Record the real appointment (booking time, attribution, suppression of every campaign) from the Calendar itself.
        $this->bookings->syncLive($ctx->eligible->prospect);

        $holder = AgencyProspectCampaignMember::query()->where('prospect_id', $ctx->eligible->prospect->id)->credited()->exists();

        // No recorded conversion (an unmatched or ambiguous booking): the conversation the prospect is actively in ends here
        // and holds the credit. When a conversion exists elsewhere this member is only closed -- never credited again.
        AgencyProspectCampaignMember::query()->whereKey($ctx->member->id)->update($holder ? [
            'scheduling_state' => null,
            'followup_cancelled_at' => DB::raw('COALESCE(followup_cancelled_at, NOW())'),
        ] : [
            'stage' => AgencyProspectStage::Booked->value,
            'scheduling_state' => null,
            'booked_at' => now(),
            'followup_cancelled_at' => DB::raw('COALESCE(followup_cancelled_at, NOW())'),
        ]);

        AgencyProspect::query()->whereKey($ctx->eligible->prospect->id)->where('status', AgencyProspectStatus::Active->value)
            ->update(['status' => AgencyProspectStatus::Booked->value]);
        AgencyProspect::query()->whereKey($ctx->eligible->prospect->id)->whereNull('booked_at')->update(['booked_at' => now()]);

        return true;
    }

    public static function isCallInvitation(string $body): bool
    {
        return preg_match('/\b(call|chat|talk|speak|phone|meeting|meet|zoom|hop on|jump on|connect)\b/i', $body) === 1
            && (str_contains($body, '?') || preg_match('~https?://~i', $body) === 1);
    }
}
