<?php

namespace Tests\Feature\AgencyOutreach;

use App\Jobs\Outreach\OutreachFollowUpJob;
use App\Jobs\Outreach\OutreachRespondJob;
use App\Library\AgencyOutreach\OutreachCalendar;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\AgencyOutreach\Concerns\BuildsOutreachFixtures;
use Tests\Feature\AgencyOutreach\Support\FakeOutreachCalendar;
use Tests\TestCase;

/**
 * Outreach conversational scheduling through the REAL inbound handler (listener -> responder job ->
 * send pipeline). Only the provider, the model and the calendar are doubles: no live Telnyx, no AI call,
 * no calendar write, no invitation, no customer message.
 *
 * Time: the inbound arrives Friday 2026-12-11 12:00 America/Chicago (18:00 UTC). The Agency calendar is
 * Central; the prospect's area code (214) is Central too, so no timezone clarification is needed.
 */
class OutreachSchedulingTest extends TestCase
{
    use RefreshDatabase;
    use BuildsOutreachFixtures;

    private const PHONE = '12145551000';

    private const SCREENSHOT = 'Sure. I will not be available for a call until tomorrow morning, around 9:30am. Will that work for you?';

    private FakeOutreachCalendar $calendar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOutreach();
        Carbon::setTestNow('2026-12-11 18:00:00 UTC');
        $this->calendar = new FakeOutreachCalendar();
        $this->app->instance(OutreachCalendar::class, $this->calendar);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * A member whose LAST outbound text asked whether a short call would make sense (message 2), at stage 3.
     *
     * @return array{0: Business, 1: AgencyProspectCampaignMember, 2: AgencyProspect, 3: AgencyProspectCampaign}
     */
    private function invited(?string $email = null, string $phone = self::PHONE, array $prospectOverrides = []): array
    {
        [, $business, $workspace] = $this->agency();
        $this->saveScript($workspace);
        $campaign = $this->managedCampaign($workspace);
        $prospect = $this->prospect($workspace, $phone, ['email' => $email] + $prospectOverrides);
        $member = $this->enroll($workspace, $campaign, $prospect);

        $this->inbound($business, 'yes sure', $phone);
        $this->inbound($business, 'ok', $phone);
        $this->assertSame('Great. Can we do a quick call about it?', $this->sentBodies()[1]);
        $this->assertSame(3, $this->member($member)->stage->value);

        return [$business, $member, $prospect, $campaign];
    }

    private function last(): string
    {
        return (string) (array_slice($this->sentBodies(), -1)[0] ?? '');
    }

    private function state(AgencyProspectCampaignMember $member): array
    {
        return (array) ($this->member($member)->scheduling_state ?? []);
    }

    private function inboundRow(AgencyProspectCampaignMember $member, int $nth = -1): AgencyProspectMessage
    {
        $rows = array_values(array_filter($this->ledger($member), static fn ($row): bool => $row->direction === 'inbound'));

        return $rows[$nth < 0 ? count($rows) + $nth : $nth];
    }

    public function test_the_screenshot_reply_is_an_accepted_invitation_and_the_requested_time_is_checked_directly(): void
    {
        $ai = $this->useFakeAi();
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00', '2026-12-14 15:00:00']);

        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        // The time the calendar returned, with weekday, date, time and timezone; not an FAQ answer or another sales link.
        $this->assertSame('Saturday, Dec 12 at 9:30 AM CST works for me. Want me to book it?', $this->last());
        $this->assertCount(3, $this->sentBodies());
        $this->assertStringNotContainsString('cal.example.test', $this->last());
        $this->assertStringNotContainsString('event booking', $this->last());
        $this->assertSame(0, $ai->callCount());

        $state = $this->state($member);
        $this->assertSame('offered', $state['phase']);
        $this->assertSame('2026-12-12T15:30:00Z', $state['slot']['start'], 'The exact offered slot is persisted.');
        $this->assertSame(5, $this->member($member)->stage->value);
        $this->assertSame([], $this->calendar->booked, 'Nothing is booked until the prospect confirms.');
        $this->assertSame('scheduling', $this->inboundRow($member)->intent);
    }

    public function test_when_the_requested_time_is_taken_the_real_slot_is_offered_never_the_asked_one(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-12 16:00:00', '2026-12-12 17:00:00']);

        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $this->assertSame("I'm not open at that exact time, but I can do Saturday, Dec 12 at 10:00 AM CST. Does that work?", $this->last());
        $this->assertStringNotContainsString('9:30', $this->last());
        $this->assertSame('2026-12-12T16:00:00Z', $this->state($member)['slot']['start']);
    }

    public function test_nothing_in_the_window_offers_the_next_real_opening_within_fourteen_days_with_its_date(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-16 21:00:00', '2027-02-01 16:00:00']);

        $this->inbound($business, 'Monday after 5 works', self::PHONE);

        $this->assertSame('Nothing is open then. The next opening I have is Wednesday, Dec 16 at 3:00 PM CST. Does that work?', $this->last());
        $this->assertSame('2026-12-16T21:00:00Z', $this->state($member)['slot']['start']);
    }

    public function test_a_range_a_window_and_a_bare_yes_each_find_the_earliest_real_slot(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-14 22:30:00', '2026-12-14 23:30:00', '2026-12-15 15:00:00']);

        $this->inbound($business, 'Monday after 5', self::PHONE);
        $this->assertSame('I can do Monday, Dec 14 at 5:30 PM CST. Does that work?', $this->last());

        $this->inbound($business, 'how about tuesday morning', self::PHONE);
        $this->assertSame('I can do Tuesday, Dec 15 at 9:00 AM CST. Does that work?', $this->last());

        [$business2, $member2] = $this->secondInvited();
        $this->inbound($business2, 'Sure', '12145552000');
        $this->assertStringStartsWith('Great! How about Monday, Dec 14 at 4:30 PM CST?', $this->last());
        $this->assertSame('offered', $this->state($member2)['phase']);
    }

    /** @return array{0: Business, 1: AgencyProspectCampaignMember} */
    private function secondInvited(): array
    {
        $business = Business::query()->orderBy('id')->firstOrFail();
        $workspace = $business->workspace;
        $campaign = AgencyProspectCampaign::query()->firstOrFail();
        $prospect = $this->prospect($workspace, '12145552000');
        $member = $this->enroll($workspace, $campaign, $prospect);
        $this->inbound($business, 'yes sure', '12145552000');
        $this->inbound($business, 'ok', '12145552000');

        return [$business, $member];
    }

    public function test_a_just_after_midnight_tomorrow_morning_asks_one_short_question_before_anything_is_offered(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-13 15:30:00']);

        // 00:30 Central on Saturday: "tomorrow morning" could be the morning that is about to start.
        Carbon::setTestNow('2026-12-12 06:30:00 UTC');
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $this->assertSame('Quick check: by "tomorrow" do you mean today, Saturday Dec 12, or tomorrow, Sunday Dec 13?', $this->last());
        $this->assertSame('clarify_date', $this->state($member)['phase']);
        $this->assertSame([], $this->calendar->booked);

        $this->inbound($business, 'tomorrow', self::PHONE);
        $this->assertSame('Sunday, Dec 13 at 9:30 AM CST works for me. Want me to book it?', $this->last());
        $this->assertSame('2026-12-13T15:30:00Z', $this->state($member)['slot']['start']);
    }

    public function test_dst_is_respected_when_tomorrow_crosses_the_spring_forward_night(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2027-03-14 14:30:00']);

        Carbon::setTestNow('2027-03-14 03:00:00 UTC'); // Saturday 21:00 CST; clocks jump overnight.
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $this->assertSame('Sunday, Mar 14 at 9:30 AM CDT works for me. Want me to book it?', $this->last());
        $this->assertSame('2027-03-14T14:30:00Z', $this->state($member)['slot']['start']);
    }

    public function test_a_confirmation_without_an_email_asks_once_keeps_the_slot_and_books_after_the_email_reply(): void
    {
        [$business, $member, $prospect] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $this->inbound($business, 'Yes, that works!', self::PHONE);
        $this->assertSame('Perfect. What is the best email for the invite?', $this->last());
        $this->assertSame('awaiting_email', $this->state($member)['phase']);
        $this->assertSame('2026-12-12T15:30:00Z', $this->state($member)['slot']['start'], 'The agreed slot survives the email question.');
        $this->assertSame([], $this->calendar->booked);

        $this->inbound($business, 'dana@maple.test', self::PHONE);

        $this->assertCount(1, $this->calendar->booked);
        $this->assertSame('2026-12-12T15:30:00Z', $this->calendar->booked[0]['start']);
        $this->assertSame('dana@maple.test', $this->calendar->booked[0]['email']);
        $this->assertSame(self::PHONE, $this->calendar->booked[0]['phone']);
        $this->assertSame("You're booked for Saturday, Dec 12 at 9:30 AM CST. A calendar invite is on its way to dana@maple.test. Where: Zoom.", $this->last());
        $this->assertSame(6, $this->member($member)->stage->value, 'The sales sequence ends with the booking.');
        $this->assertSame('booked', $this->state($member)['phase']);
        $this->assertSame('booked', $prospect->fresh()->status->value);
        $this->assertNotNull($this->member($member)->followup_cancelled_at);

        // A later reply from a booked prospect is not a sales conversation any more.
        $this->inbound($business, 'great, thanks', self::PHONE);
        $this->assertCount(5, $this->sentBodies());
    }

    public function test_a_known_email_is_reused_and_booking_follows_the_confirmation_directly(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $this->inbound($business, 'yes', self::PHONE);

        $this->assertCount(1, $this->calendar->booked);
        $this->assertSame('known@maple.test', $this->calendar->booked[0]['email']);
        $this->assertStringStartsWith("You're booked for Saturday, Dec 12 at 9:30 AM CST.", $this->last());
    }

    public function test_an_email_reply_that_changes_the_time_is_checked_as_a_new_proposal_and_needs_a_fresh_yes(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $this->inbound($business, 'sure', self::PHONE);
        $this->assertSame('awaiting_email', $this->state($member)['phase']);

        $this->inbound($business, 'dana@maple.test but 10:00 would be better', self::PHONE);

        $this->assertSame('Saturday, Dec 12 at 10:00 AM CST works for me. Want me to book it?', $this->last());
        $this->assertSame([], $this->calendar->booked);
        $this->assertSame('2026-12-12T16:00:00Z', $this->state($member)['slot']['start']);

        $this->inbound($business, 'yes', self::PHONE);
        $this->assertCount(1, $this->calendar->booked);
        $this->assertSame('2026-12-12T16:00:00Z', $this->calendar->booked[0]['start']);
        $this->assertSame('dana@maple.test', $this->calendar->booked[0]['email'], 'The email given with the change is not asked for again.');
    }

    /** Two prospect texts that arrive inside one reply delay: the older is recorded without a job, then the newer is delivered. */
    private function groupedInbound(Business $business, AgencyProspectCampaignMember $member, string $older, string $newer): void
    {
        $this->inbound($business, $older, self::PHONE, null, false);
        AgencyProspectMessage::create([
            'workspace_id' => $member->workspace_id, 'campaign_member_id' => $member->id, 'direction' => 'inbound',
            'operation_key' => 'outreach:in:grouped-older-' . uniqid(), 'body' => $older, 'status' => 'received', 'received_at' => now(),
        ]);
        $this->inbound($business, $newer, self::PHONE);
    }

    public function test_a_later_time_correction_in_the_same_burst_wins_over_the_earlier_time(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-11 21:00:00', '2026-12-11 22:00:00']);

        $this->groupedInbound($business, $member, '3pm works', 'Actually 4pm works better');

        $this->assertStringContainsString('4:00 PM', $this->last());
        $this->assertSame('2026-12-11T22:00:00Z', $this->state($member)['slot']['start'], 'The correction, not the first time, is offered.');
        $this->assertSame([], $this->calendar->booked);
    }

    public function test_a_question_in_an_earlier_message_is_kept_for_the_owner_when_the_time_is_handled(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-11 21:00:00']);

        $this->groupedInbound($business, $member, 'How much does it cost?', '3pm works');

        $this->assertStringContainsString('3:00 PM', $this->last());
        $this->assertSame(
            ['How much does it cost?'],
            \App\Models\AgencyProspectUnansweredQuestion::where('campaign_member_id', $member->id)->pluck('question')->all(),
            'The pricing question is neither dropped nor answered by the scheduling reply: the owner sees it.',
        );
    }

    public function test_a_pricing_question_after_a_time_in_the_same_burst_is_answered_not_consumed_by_scheduling(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-11 21:00:00']);

        $this->groupedInbound($business, $member, 'I can do at 3pm', 'How much does it cost?');

        $this->assertStringContainsString('Our commission is 9% of booked events.', $this->last(), 'The newest message reaches the approved answers.');
    }

    public function test_a_slot_that_disappears_before_booking_is_never_confirmed_and_a_new_one_needs_a_fresh_yes(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        // Someone else books 9:30 between the offer and the yes.
        $this->calendar->open(['2026-12-12 16:00:00']);
        $this->inbound($business, 'yes', self::PHONE);

        $this->assertSame('Sorry, that time was just taken. I can do Saturday, Dec 12 at 10:00 AM CST instead. Does that work?', $this->last());
        $this->assertSame([], $this->calendar->booked);
        $this->assertSame('offered', $this->state($member)['phase']);
        $this->assertSame('2026-12-12T16:00:00Z', $this->state($member)['slot']['start']);
        $this->assertStringNotContainsString("You're booked", implode("\n", $this->sentBodies()));

        $this->inbound($business, 'yes', self::PHONE);
        $this->assertCount(1, $this->calendar->booked);
        $this->assertSame('2026-12-12T16:00:00Z', $this->calendar->booked[0]['start']);
    }

    public function test_a_slot_the_booking_engine_refuses_at_write_time_is_also_never_confirmed(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        // The offer still looks open, but the engine's own locked re-check finds it gone.
        $this->calendar->takenAtWrite = ['2026-12-12 15:30:00'];
        $this->inbound($business, 'yes', self::PHONE);

        $this->assertSame([], $this->calendar->booked);
        $this->assertStringStartsWith('Sorry, that time was just taken.', $this->last());
        $this->assertSame('offered', $this->state($member)['phase']);
        $this->assertStringNotContainsString("You're booked", implode("\n", $this->sentBodies()));
    }

    public function test_duplicate_delivery_a_second_job_run_and_a_repeated_yes_converge_on_one_appointment_and_one_confirmation(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $key = $this->inbound($business, 'yes', self::PHONE);
        $this->deliverInbound($business, self::PHONE, $key);
        $this->deliverInbound($business, self::PHONE, $key);
        app()->call([new OutreachRespondJob($member->id, $this->inboundRow($member)->id), 'handle']);

        $this->assertCount(1, $this->calendar->booked);
        $confirmations = array_filter($this->sentBodies(), static fn (string $body): bool => str_starts_with($body, "You're booked"));
        $this->assertCount(1, $confirmations);
        $this->assertCount(1, AgencyProspectMessage::query()->where('operation_key', 'like', 'outreach:booked:%')->get());

        // A repeated confirmation after booking changes nothing.
        $this->inbound($business, 'yes!', self::PHONE);
        $this->assertCount(1, $this->calendar->booked);
        $this->assertCount(1, array_filter($this->sentBodies(), static fn (string $body): bool => str_starts_with($body, "You're booked")));
    }

    public function test_a_reply_queued_before_human_takeover_sends_nothing(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00']);

        // The reply is recorded (and would be queued) ...
        $key = $this->inbound($business, self::SCREENSHOT, self::PHONE, null, false);
        // ... a person takes over before the worker runs.
        AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['ai_paused_at' => now()]);
        $this->deliverInbound($business, self::PHONE, $key);

        $this->assertCount(2, $this->sentBodies());
        $this->assertSame('manual_hold', $this->inboundRow($member)->failure_reason);
        $this->assertSame([], $this->state($member));

        // The same for an owner reply typed by hand after the inbound.
        AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['ai_paused_at' => null]);
        $key = $this->inbound($business, self::SCREENSHOT . ' Again?', self::PHONE, null, false);
        $this->ownerRepliesByHand($business, self::PHONE, 'Hi, it is the owner. 9:30 works!');
        $this->deliverInbound($business, self::PHONE, $key);
        $this->assertCount(2, $this->sentBodies());
    }

    public function test_a_yes_queued_before_the_owner_replies_by_hand_never_books(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $key = $this->inbound($business, 'yes', self::PHONE, null, false);
        $this->ownerRepliesByHand($business, self::PHONE, 'Perfect, see you then.');
        $this->deliverInbound($business, self::PHONE, $key);

        $this->assertSame([], $this->calendar->booked);
        $this->assertCount(3, $this->sentBodies());
        $this->assertSame('manual_reply_sent', $this->inboundRow($member)->failure_reason);
    }

    public function test_a_paused_campaign_or_a_manual_booking_stops_a_queued_scheduling_reply(): void
    {
        [$business, $member, , $campaign] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00']);

        $key = $this->inbound($business, self::SCREENSHOT, self::PHONE, null, false);
        $campaign->update(['status' => 'paused']);
        $this->deliverInbound($business, self::PHONE, $key);
        $this->assertCount(2, $this->sentBodies());

        $campaign->update(['status' => 'active']);
        $this->calendar->hasManualBooking = true;
        $this->inbound($business, 'sure, tomorrow at 9:30am works', self::PHONE);
        $this->assertCount(2, $this->sentBodies());
        $this->assertSame(6, $this->member($member)->stage->value, 'A person already booked them: the sales sequence is over.');
    }

    public function test_a_calendar_that_cannot_be_checked_goes_to_the_owner_and_promises_nothing(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->throwOnSlots = true;

        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        // Never silence for an interested prospect: the Agency's own booking link, once, and no time or booking is claimed.
        $this->assertCount(3, $this->sentBodies());
        $this->assertSame('Happy to set that up. You can pick a time that works for you here: https://cal.example.test/snap', $this->last());
        $this->assertSame([], $this->calendar->booked);
        $this->assertSame('calendar_error', $this->inboundRow($member)->failure_reason);
        $this->assertSame(1, DB::table('agency_prospect_unanswered_questions')->where('campaign_member_id', $member->id)->count());
        $this->assertStringContainsString('Call time needs a person', (string) DB::table('agency_prospect_unanswered_questions')->value('question'));
        $member = $this->member($member);
        $this->assertSame(3, $member->stage->value);
        $this->assertNull($member->ai_paused_at, 'The conversation stays actionable.');
    }

    public function test_a_delayed_worker_resolves_tomorrow_from_the_inbound_time_and_never_offers_a_past_slot(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00', '2026-12-12 17:00:00']);

        // The webhook is recorded Friday 12:00 Central; its reply job is queued (here: held back) ...
        \Illuminate\Support\Facades\Queue::fake();
        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $inboundId = $this->inboundRow($member)->id;
        $this->assertCount(2, $this->sentBodies());

        // ... and the worker only gets to it Saturday 10:30 Central.
        Carbon::setTestNow('2026-12-12 16:30:00 UTC');
        app()->call([new OutreachRespondJob($member->id, $inboundId), 'handle']);

        $this->assertSame("I'm not open at that exact time, but I can do Saturday, Dec 12 at 11:00 AM CST. Does that work?", $this->last());
        $this->assertSame('2026-12-12T17:00:00Z', $this->state($member)['slot']['start']);
    }

    public function test_generic_follow_ups_are_suspended_while_scheduling(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $sent = count($this->sentBodies());

        AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['followup_at' => now()->subHour(), 'followup_sent_at' => null, 'followup_cancelled_at' => null]);
        (new OutreachFollowUpJob($member->id))->handle(app(\App\Library\AgencyOutreach\OutreachEligibility::class), app(\App\Library\AgencyOutreach\OutreachSendPipeline::class));

        $this->assertCount($sent, $this->sentBodies());
        $this->assertNotNull($this->member($member)->followup_cancelled_at);
    }

    public function test_a_normal_faq_still_reaches_its_approved_answer_and_does_not_touch_scheduling(): void
    {
        $ai = $this->useFakeAi();
        [$business, $member] = $this->invited();
        $this->calendar->open(['2026-12-12 15:30:00']);

        $this->inbound($business, 'How much does it cost?', self::PHONE);

        $this->assertSame('Our commission is 9% of booked events. Book a quick call here: https://cal.example.test/snap', $this->last());
        $this->assertSame([], $this->state($member));
        $this->assertSame(0, $ai->callCount());
    }

    public function test_without_a_configured_calendar_the_scripted_booking_link_flow_is_unchanged(): void
    {
        [$business, $member] = $this->invited();
        $this->calendar->configured = false;

        $this->inbound($business, 'sounds good', self::PHONE);

        $this->assertSame('Book a quick call here: https://cal.example.test/snap', $this->last());
        $this->assertSame([], $this->state($member));
    }

    // ------------------------------------------------------------------ review round 2

    public function test_a_refusal_of_the_offered_time_never_books_even_with_a_known_email(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $before = count($this->sentBodies());

        $this->inbound($business, "No, 9:30 AM won't work", self::PHONE);

        $this->assertSame([], $this->calendar->booked);
        $this->assertSame('No problem. What day and time work best for you?', $this->last());
        $this->assertCount($before + 1, $this->sentBodies());
        $this->assertStringNotContainsString("You're booked", implode("\n", $this->sentBodies()));
        $this->assertSame('asking', $this->state($member)['phase']);
        $this->assertSame(5, $this->member($member)->stage->value);
    }

    public function test_a_refusal_with_a_correction_checks_the_new_time_and_waits_for_a_fresh_yes(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $this->inbound($business, "9:30 won't work, but 10 would", self::PHONE);

        $this->assertSame('Saturday, Dec 12 at 10:00 AM CST works for me. Want me to book it?', $this->last());
        $this->assertSame([], $this->calendar->booked);
        $this->assertSame('2026-12-12T16:00:00Z', $this->state($member)['slot']['start']);

        $this->inbound($business, 'yes', self::PHONE);
        $this->assertCount(1, $this->calendar->booked);
        $this->assertSame('2026-12-12T16:00:00Z', $this->calendar->booked[0]['start']);
    }

    public function test_an_unmapped_number_with_a_far_away_host_asks_for_the_zone_then_recalculates_tomorrow_from_the_original_timestamp(): void
    {
        $this->calendar->timezone = 'Europe/Vilnius';
        [$business, $member] = $this->invited(null, '18005551000');
        // Original message: Saturday 2026-12-12 02:00 UTC (Vilnius 04:00 Saturday). Guessed in Vilnius "tomorrow" would be Sunday the 13th.
        Carbon::setTestNow('2026-12-12 02:00:00 UTC');
        $this->calendar->open(['2026-12-12 17:30:00', '2026-12-13 07:30:00']);
        $this->inbound($business, 'Sure, tomorrow at 9:30am works', '18005551000');

        $this->assertSame('Quick check: what time zone are you in? I want to book the right time.', $this->last());
        $this->assertSame('clarify_tz', $this->state($member)['phase']);
        $this->assertSame([], $this->calendar->booked);
        $sent = count($this->sentBodies());

        // The answer arrives later; the date is still relative to the ORIGINAL message, in the confirmed zone.
        Carbon::setTestNow('2026-12-12 02:30:00 UTC');
        $this->inbound($business, 'Pacific', '18005551000');

        // Original instant = Friday Dec 11 18:00 Pacific, so "tomorrow 9:30am" is Saturday Dec 12 09:30 PST = 17:30 UTC.
        $this->assertSame('Saturday, Dec 12 at 9:30 AM PST works for me. Want me to book it?', $this->last());
        $this->assertCount($sent + 1, $this->sentBodies());
        $state = $this->state($member);
        $this->assertSame('2026-12-12T17:30:00Z', $state['slot']['start']);
        $this->assertSame('America/Los_Angeles', $state['tz']);
        $this->assertTrue($state['tz_certain']);
    }

    public function test_a_known_prospect_location_is_used_without_asking_and_beats_a_conflicting_area_code(): void
    {
        $this->calendar->timezone = 'Europe/Vilnius';
        // An unmapped number, but the prospect is on file in California (one zone).
        [$business, $member] = $this->invited(null, '18005551000', ['city' => 'Fresno', 'state' => 'CA']);
        $this->calendar->open(['2026-12-12 17:30:00']);

        $this->inbound($business, 'Sure, tomorrow at 9:30am works', '18005551000');

        $this->assertSame('Saturday, Dec 12 at 9:30 AM PST works for me. Want me to book it?', $this->last());
        $this->assertSame('offered', $this->state($member)['phase']);
        $this->assertSame('America/Los_Angeles', $this->state($member)['tz']);
    }

    public function test_a_split_state_is_not_a_reliable_location_so_an_unmapped_number_still_asks(): void
    {
        $this->calendar->timezone = 'Europe/Vilnius';
        [$business, $member] = $this->invited(null, '18005551000', ['city' => 'Houston', 'state' => 'TX']);

        $this->inbound($business, 'Sure, tomorrow at 9:30am works', '18005551000');

        $this->assertSame('clarify_tz', $this->state($member)['phase']);
    }

    public function test_an_older_worker_that_finishes_last_cannot_book_over_a_newer_offer(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $offerRev = $this->state($member)['rev'];
        $sent = count($this->sentBodies());

        // Worker A ("yes" to 9:30) is inside the booking write when a newer operation publishes a 10:00 offer.
        $this->calendar->onBook = function () use ($member, $offerRev): void {
            AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['scheduling_state' => json_encode([
                'phase' => 'offered', 'rev' => $offerRev + 1, 'tz' => 'America/Chicago', 'tz_certain' => false,
                'slot' => ['start' => '2026-12-12T16:00:00Z', 'label' => 'Saturday, Dec 12 at 10:00 AM CST', 'booking_type_id' => 7],
            ])]);
        };
        $this->inbound($business, 'yes', self::PHONE);

        $this->assertSame([], $this->calendar->booked, 'The appointment rolled back: the confirmed offer had changed.');
        $this->assertCount($sent, $this->sentBodies(), 'The stale worker says nothing.');
        $state = $this->state($member);
        $this->assertSame($offerRev + 1, $state['rev'], 'The newer state survives.');
        $this->assertSame('2026-12-12T16:00:00Z', $state['slot']['start']);
        $this->assertSame('stale_scheduling_state', $this->inboundRow($member)->failure_reason);
    }

    public function test_an_older_worker_cannot_publish_or_restore_an_offer_over_a_newer_one(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $sent = count($this->sentBodies());

        // Worker A is checking availability for its offer when worker B finishes and publishes a newer offer.
        $this->calendar->onSlots = function () use ($member): void {
            AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['scheduling_state' => json_encode([
                'phase' => 'offered', 'rev' => 1, 'tz' => 'America/Chicago', 'tz_certain' => false,
                'slot' => ['start' => '2026-12-12T16:00:00Z', 'label' => 'Saturday, Dec 12 at 10:00 AM CST', 'booking_type_id' => 7],
            ])]);
        };
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $this->assertCount($sent, $this->sentBodies(), 'The older worker published nothing.');
        $state = $this->state($member);
        $this->assertSame(1, $state['rev']);
        $this->assertSame('2026-12-12T16:00:00Z', $state['slot']['start'], 'B\'s offer is untouched, not restored or overwritten.');
    }

    public function test_a_yes_is_bound_to_the_booking_type_it_was_offered_on_when_the_calendar_changes(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        // Both booking types (7 and 8) are free at the same instant.
        $this->calendar->open(['2026-12-12 15:30:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $this->assertSame(7, $this->state($member)['slot']['booking_type_id']);

        // The campaign's calendar is re-pointed to another booking type before the yes arrives.
        $this->calendar->typeId = 8;
        $this->inbound($business, 'yes', self::PHONE);

        $this->assertSame([], $this->calendar->booked, 'The replacement type is never booked on the old yes.');
        $this->assertSame('Our calendar was just updated, so I checked it again. I can do Saturday, Dec 12 at 9:30 AM CST. Does that work?', $this->last());
        $this->assertSame(8, $this->state($member)['slot']['booking_type_id']);
        $this->assertStringNotContainsString("You're booked", implode("\n", $this->sentBodies()));

        $this->inbound($business, 'yes', self::PHONE);
        $this->assertCount(1, $this->calendar->booked);
        $this->assertSame(8, $this->calendar->booked[0]['type']);
    }

    // ------------------------------------------------------------------ review round 3

    public function test_a_hedge_is_not_agreement_the_offer_stays_pending_and_a_later_clear_yes_books_exactly_once(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $offer = $this->state($member);
        $sent = count($this->sentBodies());

        $this->inbound($business, 'Let me check if that works', self::PHONE);

        $this->assertSame([], $this->calendar->booked);
        $this->assertCount($sent, $this->sentBodies(), 'No confirmation and no other text.');
        $this->assertSame('offered', $this->state($member)['phase']);
        $this->assertSame($offer['slot'], $this->state($member)['slot'], 'The offer is still pending, unchanged.');

        $this->inbound($business, 'Yes, that works', self::PHONE);

        $this->assertCount(1, $this->calendar->booked);
        $this->assertCount(1, array_filter($this->sentBodies(), static fn (string $body): bool => str_starts_with($body, "You're booked")));
    }

    public function test_an_explicitly_chosen_date_survives_a_later_timezone_answer(): void
    {
        // An unmapped number, host in Central: "tomorrow morning" at 00:06 is first a date question, then a zone question.
        [$business, $member] = $this->invited(null, '18005551000');
        $this->calendar->open(['2026-12-12 14:30:00', '2026-12-13 14:30:00']);

        Carbon::setTestNow('2026-12-12 06:06:00 UTC'); // Saturday 00:06 Central
        $this->inbound($business, 'Sure, tomorrow morning around 9:30', '18005551000');
        $this->assertSame('Quick check: by "tomorrow" do you mean today, Saturday Dec 12, or tomorrow, Sunday Dec 13?', $this->last());

        Carbon::setTestNow('2026-12-12 06:08:00 UTC');
        $this->inbound($business, 'this morning', '18005551000');
        $this->assertSame('Quick check: what time zone are you in? I want to book the right time.', $this->last());
        $this->assertSame('clarify_tz', $this->state($member)['phase']);

        Carbon::setTestNow('2026-12-12 06:10:00 UTC');
        $this->inbound($business, 'Eastern', '18005551000');

        // The date the prospect selected (Saturday the 12th), 9:30 in the zone they then confirmed.
        $this->assertSame('Saturday, Dec 12 at 9:30 AM EST works for me. Want me to book it?', $this->last());
        $this->assertSame('2026-12-12T14:30:00Z', $this->state($member)['slot']['start']);
        $this->assertSame([], $this->calendar->booked);
    }

    public function test_the_revision_keeps_increasing_when_a_failed_send_restores_the_prior_offer_so_the_older_worker_stays_stale(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $previous = $this->state($member);
        $rev = $previous['rev'];
        $sent = count($this->sentBodies());

        // Worker A (the "yes" to 9:30) read revision $rev. Inside its booking write, worker B publishes a 10:00 offer
        // (rev + 1), B's send fails, and B's cleanup restores the prior offer.
        $this->calendar->onBook = function () use ($member, $previous, $rev): void {
            AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['scheduling_state' => json_encode(array_replace($previous, [
                'rev' => $rev + 1, 'slot' => ['start' => '2026-12-12T16:00:00Z', 'label' => 'Saturday, Dec 12 at 10:00 AM CST', 'booking_type_id' => 7],
            ]))]);
            app(\App\Library\AgencyOutreach\OutreachScheduler::class)->restoreState((int) $member->id, $rev + 1, $previous);
        };
        $this->inbound($business, 'yes', self::PHONE);

        $this->assertSame([], $this->calendar->booked, 'A stays stale: the restored content must not revive revision N.');
        $this->assertCount($sent, $this->sentBodies());
        $state = $this->state($member);
        $this->assertSame($rev + 2, $state['rev'], 'The revision only ever goes up.');
        $this->assertSame('2026-12-12T15:30:00Z', $state['slot']['start'], 'The business content is the prior offer again.');
        $this->assertSame('stale_scheduling_state', $this->inboundRow($member)->failure_reason);

        // A legitimate new reply reads the current revision and proceeds.
        $this->inbound($business, 'yes', self::PHONE);
        $this->assertCount(1, $this->calendar->booked);
        $this->assertSame('2026-12-12T15:30:00Z', $this->calendar->booked[0]['start']);
    }

    public function test_an_older_worker_cannot_publish_after_a_failed_send_restored_no_prior_state_and_a_new_reply_still_can(): void
    {
        [$business, $member] = $this->invited('known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00', '2026-12-12 16:00:00']);
        $sent = count($this->sentBodies());

        // A read "no state" (revision 0). B publishes revision 1, its send fails, and the restore leaves only a revision marker.
        $this->calendar->onSlots = function () use ($member): void {
            AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['scheduling_state' => json_encode([
                'phase' => 'offered', 'rev' => 1, 'tz' => 'America/Chicago', 'tz_certain' => false,
                'slot' => ['start' => '2026-12-12T16:00:00Z', 'label' => 'x', 'booking_type_id' => 7],
            ])]);
            app(\App\Library\AgencyOutreach\OutreachScheduler::class)->restoreState((int) $member->id, 1, null);
        };
        $this->inbound($business, self::SCREENSHOT, self::PHONE);

        $this->assertCount($sent, $this->sentBodies(), 'A publishes nothing.');
        $this->assertSame(['rev' => 2], $this->state($member));

        $this->inbound($business, self::SCREENSHOT, self::PHONE);
        $this->assertSame('Saturday, Dec 12 at 9:30 AM CST works for me. Want me to book it?', $this->last());
        $this->assertSame(3, $this->state($member)['rev']);
    }
}
