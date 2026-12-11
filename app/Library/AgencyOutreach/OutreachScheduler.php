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
    ) {
    }

    public function handle(AgencyProspectCampaignMember $member, AgencyProspectMessage $inbound, OutreachEligibilityResult $eligible): ?OutreachSchedulingResult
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
        if ($phase === null && ($lastOutbound === null || ! self::isCallInvitation((string) $lastOutbound))) {
            return null;
        }

        $script = OutreachScript::forCampaign($eligible->workspace, $eligible->campaign);
        $url = $script->calendarUrl();
        $at = $inbound->created_at instanceof Carbon ? $inbound->created_at : Carbon::now();
        $hint = OutreachAreaCodeZones::forPhone((string) $eligible->prospect->phone);
        $target = $this->calendar->resolve($eligible->workspace, $url);
        $zoneGuess = (string) ($state['tz'] ?? $hint ?? $target?->timezone ?? config('app.timezone', 'UTC'));
        $request = OutreachSchedulingParser::parse($body, $at, $zoneGuess);
        $email = OutreachSchedulingParser::email($body);

        $strongFaq = in_array(OutreachIntentClassifier::classify($body), [
            OutreachIntentClassifier::PRICING, OutreachIntentClassifier::LOCATION, OutreachIntentClassifier::FOUND_YOU,
            OutreachIntentClassifier::WEBSITE, OutreachIntentClassifier::NAME, OutreachIntentClassifier::WHAT_WE_DO,
        ], true);

        if ($phase === null) {
            $proposal = $request->isProposal() && OutreachSchedulingParser::hasSchedulingCue($body);

            if (! ($proposal || OutreachSchedulingParser::isBareAcceptance($body)) || ($strongFaq && ! OutreachSchedulingParser::accepts($body))) {
                return null;
            }
        } elseif ($strongFaq && ! $request->isProposal() && $email === null && ! OutreachSchedulingParser::affirms($body)) {
            // A real question mid-scheduling still reaches the approved answers (the slot offer stays).
            return null;
        }

        // No calendar of this app configured: the scripted booking-link flow is the whole story, as before.
        if ($target === null && ! $this->calendar->configured($eligible->workspace, $url)) {
            return null;
        }

        $ctx = new class($member, $inbound, $eligible, $target, $at, $hint, $state) {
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
            ) {
            }
        };

        if ($target === null) {
            return $this->surface($ctx, 'calendar_unavailable', 'the scheduling calendar is not bookable right now');
        }

        // Zone: what the prospect said, else what we saved, else the area-code HINT, else the calendar's own zone.
        if ($request->timezone !== null) {
            [$ctx->tz, $ctx->certain] = [$request->timezone, true];
        } elseif (($state['tz_certain'] ?? false) === true && isset($state['tz'])) {
            [$ctx->tz, $ctx->certain] = [(string) $state['tz'], true];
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

            return $this->surface($ctx, 'calendar_error', 'availability could not be checked');
        }
    }

    // ------------------------------------------------------------------ phases

    private function propose(object $ctx, OutreachTimeRequest $request, ?string $email, bool $lost = false): OutreachSchedulingResult
    {
        if ($this->manualBooking($ctx)) {
            return new OutreachSchedulingResult('manual_booking');
        }

        $local = $ctx->at->copy()->setTimezone($ctx->tz);

        // "Tomorrow morning" a few minutes after midnight: the prospect may mean the morning that is about to start.
        if ($request->relative === 'tomorrow' && $local->hour < 4 && ! ($ctx->state['date_clarified'] ?? false)) {
            $today = $local->copy()->startOfDay();

            return $this->ask($ctx, 'clarify_date', sprintf(
                'Quick check: by "tomorrow" do you mean today, %s, or tomorrow, %s?',
                $today->format('l M j'), $today->copy()->addDay()->format('l M j')
            ), ['request' => $request->toArray(), 'date_clarified' => true]);
        }

        // An area code is only a hint: when it would put the same wall-clock time at a different instant than the
        // calendar's own zone, ask once which zone they mean instead of booking the wrong hour.
        if (! $ctx->certain && $ctx->hint !== null && $ctx->hint !== $ctx->target->timezone
            && in_array($request->kind, [OutreachTimeRequest::EXACT, OutreachTimeRequest::RANGE, OutreachTimeRequest::WINDOW], true)
            && ! ($ctx->state['tz_asked'] ?? false)) {
            $probe = ($request->date ?? $local->toDateString()) . ' 12:00';

            if (Carbon::parse($probe, $ctx->hint)->utcOffset() !== Carbon::parse($probe, $ctx->target->timezone)->utcOffset()) {
                return $this->ask($ctx, 'clarify_tz', 'Quick check: what time zone are you in? I want to book the right time.', [
                    'request' => $request->toArray(), 'tz_asked' => true, 'date_clarified' => $ctx->state['date_clarified'] ?? false,
                ]);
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
            $lost => "Sorry, that time was just taken. I can do {$label} instead. Does that work?",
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

    private function onOffered(object $ctx, OutreachTimeRequest $request, ?string $email): ?OutreachSchedulingResult
    {
        $offered = Carbon::parse((string) ($ctx->state['slot']['start'] ?? ''))->utc();

        if ($request->isProposal() && ! $this->matches($request, $offered, $ctx->tz)) {
            return $this->propose($ctx, $request, $email);
        }

        if ($request->isProposal() || OutreachSchedulingParser::affirms((string) $ctx->inbound->body) || $email !== null) {
            return $this->confirm($ctx, $email);
        }

        if (OutreachSchedulingParser::declines((string) $ctx->inbound->body)) {
            return $this->ask($ctx, 'asking', 'No problem. What day and time work best for you?', []);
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

        if ($email === null) {
            return $this->surface($ctx, 'email_needed', 'the invite email was not provided');
        }

        return $this->book($ctx, $email);
    }

    private function onClarification(object $ctx, OutreachTimeRequest $reply): OutreachSchedulingResult
    {
        $pending = OutreachTimeRequest::fromArray((array) ($ctx->state['request'] ?? []));
        $text = OutreachIntentClassifier::normalise((string) $ctx->inbound->body);
        $local = $ctx->at->copy()->setTimezone($ctx->tz)->startOfDay();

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
        }

        // `relative` is cleared above for a resolved date, so the same ambiguity is never asked twice.
        $ctx->state['tz'] = $ctx->tz;
        $ctx->state['tz_certain'] = $ctx->certain;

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

        if ($ctx->eligible->prospect->email !== $email) {
            AgencyProspect::query()->whereKey($ctx->eligible->prospect->id)->update(['email' => $email]);
        }

        // Revalidate through the same slot source the offer came from, then again under the engine's own locks.
        $stillOpen = collect($this->calendar->slotsForDay($ctx->eligible->workspace, $ctx->target, $start->copy()->setTimezone($ctx->tz)->toDateString(), $ctx->tz))
            ->contains(fn (Carbon $open): bool => $open->equalTo($start));

        $appointment = null;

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

                    // Same transaction as the appointment: the agreed slot and the booking can never disagree.
                    $locked->update([
                        'scheduling_state' => $this->mergeState($ctx, 'booked', ['slot' => $slot, 'email' => $email, 'appointment_uid' => $uid]),
                        'followup_cancelled_at' => $locked->followup_cancelled_at ?? now(),
                    ]);
                });
            } catch (OutreachAlreadyBookedException) {
                $appointment = null;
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

        // Someone took it: offer a fresh slot near the original request and wait for a fresh yes.
        $original = new OutreachTimeRequest(
            OutreachTimeRequest::EXACT,
            $start->copy()->setTimezone($ctx->tz)->toDateString(),
            $start->copy()->setTimezone($ctx->tz)->hour * 60 + $start->copy()->setTimezone($ctx->tz)->minute,
            $start->copy()->setTimezone($ctx->tz)->hour * 60 + $start->copy()->setTimezone($ctx->tz)->minute,
        );

        return $this->propose($ctx, $original, $email, true);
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
        ));

        // "Booked" is only ever said after the appointment exists; the sales sequence ends with this message.
        if ($result->send?->isSent()) {
            AgencyProspect::query()->whereKey($ctx->eligible->prospect->id)->update(['status' => AgencyProspectStatus::Booked->value, 'booked_at' => now()]);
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
        $today = $ctx->at->copy()->setTimezone($tz)->startOfDay();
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
    private function send(object $ctx, string $text, array $newState): OutreachSchedulingResult
    {
        $member = $ctx->member->fresh() ?? $ctx->member;
        $previous = $member->scheduling_state;

        AgencyProspectCampaignMember::query()->whereKey($member->id)->update([
            'scheduling_state' => json_encode($newState),
            'followup_cancelled_at' => DB::raw('COALESCE(followup_cancelled_at, NOW())'),
        ]);

        $result = $this->pipeline->run($member->id, new OutreachSendPlan(
            operationKey: 'outreach:reply:' . $ctx->inbound->id,
            body: $text,
            source: AgencyProspectMessage::SOURCE_DETERMINISTIC,
            purpose: AgencyProspectMessage::PURPOSE_AI_REPLY,
            stageFrom: $member->stage->value,
            stageTo: AgencyProspectStage::SchedulingConfirmation->value,
            intent: self::INTENT,
            scriptVersion: OutreachScript::forCampaign($ctx->eligible->workspace, $ctx->eligible->campaign)->version(),
            suppressAfterManualReply: true,
        ), fn () => AgencyProspectMessage::query()
            ->where('campaign_member_id', $member->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)
            ->where('id', '>', $ctx->inbound->id)
            ->exists() ? 'superseded_by_newer_inbound' : null);

        $reason = $this->reason($result);

        if ($reason !== null) {
            AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['scheduling_state' => $previous === null ? null : json_encode($previous)]);
        }

        return new OutreachSchedulingResult($reason);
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
    private function surface(object $ctx, string $reason, string $why): OutreachSchedulingResult
    {
        $this->unanswered->record($ctx->member, $ctx->inbound, ['Call time needs a person (' . $why . '): ' . mb_substr(trim((string) $ctx->inbound->body), 0, 300)]);

        return new OutreachSchedulingResult($reason);
    }

    /** A person already booked this prospect on the Agency calendar: the sales sequence is over and nothing is sent. */
    private function manualBooking(object $ctx): bool
    {
        if (! $this->calendar->hasUpcomingAppointment($ctx->target, $ctx->eligible->prospect)) {
            return false;
        }

        AgencyProspectCampaignMember::query()->whereKey($ctx->member->id)->update([
            'stage' => AgencyProspectStage::Booked->value,
            'scheduling_state' => null,
            'followup_cancelled_at' => DB::raw('COALESCE(followup_cancelled_at, NOW())'),
        ]);

        return true;
    }

    public static function isCallInvitation(string $body): bool
    {
        return preg_match('/\b(call|chat|talk|speak|phone|meeting|meet|zoom|hop on|jump on|connect)\b/i', $body) === 1
            && (str_contains($body, '?') || preg_match('~https?://~i', $body) === 1);
    }
}
