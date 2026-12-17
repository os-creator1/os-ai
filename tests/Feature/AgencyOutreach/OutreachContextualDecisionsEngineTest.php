<?php

namespace Tests\Feature\AgencyOutreach;

use App\Jobs\Outreach\OutreachFollowUpJob;
use App\Library\AgencyOutreach\OutreachCalendar;
use App\Library\AgencyOutreach\OutreachScriptManager;
use App\Library\Ai\AiCompletionResult;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\Blacklists;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\AgencyOutreach\Concerns\BuildsOutreachFixtures;
use Tests\Feature\AgencyOutreach\Support\FakeOutreachCalendar;
use Tests\TestCase;

/**
 * The three production problems of campaign "26", reproduced through the REAL inbound path (listener -> responder job -> send
 * pipeline) with only the provider, the model and the calendar as doubles:
 *   1. an approved answer is not found for an obvious paraphrase ("How can I help you?"),
 *   2. a polite rejection ("we are booked to the brim") is answered with the next pitch,
 *   3. an accepted call invitation ("Yes can we chat tomorrow?") gets no scheduling reply.
 * Sequential database writes only. Time: Friday 2026-12-11 12:00 America/Chicago.
 */
class OutreachContextualDecisionsEngineTest extends TestCase
{
    use RefreshDatabase;
    use BuildsOutreachFixtures;

    private const CHICAGO = '12145551000';

    private const LA = '17144834996';

    private const PITCH = 'I work with photobooth rentals to help fill open dates with higher-paying events. You only pay if we bring you bookings.';

    private const INVITE = 'Would it make sense to do a short call to see if this could work for you?';

    private const HELP = 'Fixture: we help photo booth owners fill open dates.';

    private const LINK = 'https://cal.example.test/snap';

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
     * @param  array<string, mixed>  $script
     * @param  list<array<string, mixed>>|null  $faq
     * @param  bool  $linkStep  false = the sequence ends with the invitation (no calendar-link step), like campaign "26"
     * @return array{0: Workspace, 1: Business, 2: AgencyProspectCampaignMember, 3: AgencyProspectCampaign, 4: AgencyProspect}
     */
    private function scenario(string $phone = self::CHICAGO, array $script = [], ?array $faq = null, bool $linkStep = false, array $campaign = [], array $prospect = []): array
    {
        [, $business, $workspace] = $this->agency();
        $steps = [
            ['id' => 'pitch', 'body' => self::PITCH, 'advance_on' => 'reply'],
            ['id' => 'invite', 'body' => self::INVITE, 'advance_on' => 'reply'],
        ];

        if ($linkStep) {
            $steps[] = ['id' => 'link', 'body' => 'Book a quick call here: {{calendar_link}}', 'advance_on' => 'reply'];
        }

        $this->saveScript($workspace, $script + ['sequence_steps' => $steps]);

        if ($faq !== null) {
            OutreachScriptManager::save($workspace, ['faq_entries' => $faq]);
        }

        $camp = $this->managedCampaign($workspace, $campaign);
        $person = $this->prospect($workspace, $phone, $prospect);
        $member = $this->enroll($workspace, $camp, $person);

        return [$workspace, $business, $member, $camp, $person];
    }

    private function last(): string
    {
        return (string) (array_slice($this->sentBodies(), -1)[0] ?? '');
    }

    private function state(AgencyProspectCampaignMember $member): array
    {
        return (array) ($this->member($member)->scheduling_state ?? []);
    }

    private function openQuestions(Workspace $workspace): array
    {
        return DB::table('agency_prospect_unanswered_questions')->where('workspace_id', $workspace->id)->where('status', 'open')->orderBy('id')->pluck('question')->all();
    }

    private function reason(AgencyProspectCampaignMember $member): ?string
    {
        $rows = array_values(array_filter($this->ledger($member), static fn ($row): bool => $row->direction === 'inbound'));

        return $rows === [] ? null : end($rows)->failure_reason;
    }

    /** Open every half hour 9:00-16:30 Central on each of the next fifteen days (real slot rows, never invented). */
    private function openCalendar(): void
    {
        $slots = [];

        for ($day = 0; $day < 15; $day++) {
            foreach ([15, 16, 17, 18, 19, 20, 21, 22] as $hour) {
                $slots[] = Carbon::parse('2026-12-11', 'UTC')->addDays($day)->setTime($hour, 0)->toDateTimeString();
            }
        }

        $this->calendar->open($slots);
    }

    /** A message that arrived and is recorded but not yet answered (inside the reply delay): the next delivered message answers the whole group. */
    public function pend(Business $business, AgencyProspectCampaignMember $member, string $body): void
    {
        $this->inbound($business, $body, self::CHICAGO, deliver: false);
        app(\App\Library\AgencyOutreach\OutreachInboundLedger::class)->record($member->fresh(), 'operation:' . (++$this->outreachOperationSeq), $body);
    }

    /** The prospect has been pitched and invited: stage 3, the last outbound is the call invitation. */
    private function invitedVia(Business $business, string $phone): void
    {
        $this->inbound($business, 'yes sure', $phone);
        $this->inbound($business, 'ok', $phone);
        $this->assertSame(self::INVITE, $this->last());
    }

    // ------------------------------------------------------------------ 1. approved answers

    /** @return array<string, array{0: string}> */
    public static function helpVariants(): array
    {
        return array_map(static fn (string $q): array => [$q], [
            'How can I help you?', 'How may we help?', 'How can we assist you?', 'What can I do for you?',
            'How can I be of assistance?', 'What do you need help with?', 'Hi Matt! How can I help you?',
            'Good morning, yes this is CaptureBoothNC. How may we help?', 'Yes, this is us. How can we help you today?',
            'HOW CAN WE HELP??', 'how can i help you - Matt, CaptureBoothNC',
        ]);
    }

    #[DataProvider('helpVariants')]
    public function test_every_help_offer_variant_selects_the_same_approved_answer_and_never_reaches_unanswered(string $question): void
    {
        $ai = $this->useFakeAi();
        [$workspace, $business] = $this->scenario(faq: [
            ['id' => 'help', 'question' => 'How can I help you?', 'answer' => self::HELP],
            ['id' => 'fee', 'question' => 'What is the monthly fee?', 'answer' => 'Fixture: the monthly fee is $500.'],
        ]);

        $this->inbound($business, $question, self::CHICAGO);

        $this->assertStringStartsWith(self::HELP, $this->sentBodies()[0]);
        $this->assertStringNotContainsString('monthly fee', $this->sentBodies()[0]);
        $this->assertSame([], $this->openQuestions($workspace), 'A question that was answered is never queued for the owner.');
        $this->assertSame(0, $ai->callCount(), 'Deterministic matching settles it: no model call.');
    }

    public function test_a_qualified_or_different_question_is_not_answered_with_the_help_offer_answer(): void
    {
        [$workspace, $business] = $this->scenario(faq: [
            ['id' => 'help', 'question' => 'How can I help you?', 'answer' => self::HELP],
        ]);

        $this->inbound($business, 'How can I help you with pricing?', self::CHICAGO);

        $this->assertStringNotContainsString(self::HELP, $this->sentBodies()[0]);
    }

    public function test_with_no_entry_for_it_the_help_offer_is_answered_by_the_agencys_what_we_do_answer(): void
    {
        [, $business] = $this->scenario();

        $this->inbound($business, 'Hi! How may we help?', self::CHICAGO);

        $this->assertStringStartsWith('We get venues photo booth bookings.', $this->sentBodies()[0]);
    }

    public function test_a_paraphrase_the_rules_cannot_place_is_selected_by_the_bounded_model_from_approved_ids_only(): void
    {
        $ai = $this->useFakeAi();
        $ai->queueResult(AiCompletionResult::success('{"matches":[{"n":1,"id":"help"}]}', 'fake-model', 30, 8));
        [$workspace, $business] = $this->scenario(faq: [['id' => 'help', 'question' => 'How can I help you?', 'answer' => self::HELP]]);

        $this->inbound($business, 'Could you remind me what it is you folks provide?', self::CHICAGO);

        $this->assertStringStartsWith(self::HELP, $this->sentBodies()[0]);
        $this->assertSame(1, $ai->callCount());
        $this->assertSame([], $this->openQuestions($workspace));
    }

    public function test_a_model_that_names_an_unknown_id_or_writes_its_own_answer_never_sends_anything_it_made_up(): void
    {
        $ai = $this->useFakeAi();
        $ai->queueResult(AiCompletionResult::success('{"matches":[{"n":1,"id":"ghost"}]}', 'fake-model', 30, 8));
        [$workspace, $business] = $this->scenario(faq: [['id' => 'help', 'question' => 'How can I help you?', 'answer' => self::HELP]]);

        $this->inbound($business, 'Could you remind me what it is you folks provide?', self::CHICAGO);

        $this->assertStringNotContainsString(self::HELP, $this->sentBodies()[0]);
        $this->assertCount(1, $this->openQuestions($workspace));
    }

    public function test_the_model_is_not_called_when_the_agency_keeps_ai_matching_off(): void
    {
        $ai = $this->useFakeAi();
        [$workspace, $business] = $this->scenario(script: ['ai_enabled' => false], faq: [['id' => 'help', 'question' => 'How can I help you?', 'answer' => self::HELP]]);

        $this->inbound($business, 'Could you remind me what it is you folks provide?', self::CHICAGO);

        $this->assertSame(0, $ai->callCount());
        $this->assertCount(1, $this->openQuestions($workspace));
    }

    public function test_equivalent_unanswered_questions_make_one_open_item_not_one_per_wording(): void
    {
        [$workspace, $business] = $this->scenario(faq: [['id' => 'fee', 'question' => 'What is the monthly fee?', 'answer' => 'Fixture: the monthly fee is $500.']]);
        $phone = self::CHICAGO;

        $this->inbound($business, 'How can I help you?', $phone);
        $this->inbound($business, 'How may we help?', $phone);
        $this->inbound($business, 'Good morning, how can we assist you?', $phone);

        $this->assertCount(1, $this->openQuestions($workspace));
    }

    public function test_an_answer_taught_for_another_campaign_does_not_answer_this_one(): void
    {
        [$workspace, $business] = $this->scenario();
        $other = $this->managedCampaign($workspace, ['name' => 'A different campaign']);
        OutreachScriptManager::save($workspace, ['faq_entries' => [['id' => 'help', 'question' => 'How can I help you?', 'answer' => self::HELP, 'campaign_ids' => [(int) $other->id]]]]);

        $this->inbound($business, 'How can I help you?', self::CHICAGO);

        $this->assertStringNotContainsString(self::HELP, $this->sentBodies()[0]);
        $this->assertCount(1, $this->openQuestions($workspace));
    }

    // ------------------------------------------------------------------ 2. rejection

    public function test_the_screenshot_rejection_stops_the_sequence_and_sends_nothing_more(): void
    {
        [$workspace, $business, $member, , $prospect] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);
        $this->assertSame(self::PITCH, $this->last());
        $before = count($this->sentBodies());
        AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['followup_cancelled_at' => null, 'followup_sent_at' => null]);

        $this->inbound($business, "We appreciate the offer but we are booked to the brim. Happy Holidays\nCaptureBoothNC & Coolbeans SIPS", self::CHICAGO);

        $this->assertCount($before, $this->sentBodies(), 'The call invitation must never be sent.');
        $this->assertNotContains(self::INVITE, $this->sentBodies());
        $member = $this->member($member);
        $this->assertSame(99, $member->stage->value);
        $this->assertNotNull($member->followup_cancelled_at, 'Pending follow-ups are cancelled.');
        $prospect = $prospect->fresh();
        $this->assertSame('stopped', is_object($prospect->status) ? $prospect->status->value : $prospect->status);
        $this->assertSame(AgencyProspect::STOP_REJECTED, $prospect->stop_reason, 'A polite no is a rejection, not a carrier opt-out.');
        $this->assertSame(0, Blacklists::query()->count(), 'No permanent opt-out is recorded.');
        $this->assertNotSame('booked', is_object($prospect->status) ? $prospect->status->value : $prospect->status);
        $this->assertNull($member->booked_at, 'Being fully booked is not a MotionGrove appointment.');
        $this->assertSame('rejected', $this->reason($member));

        // A later nudge or pleasantry from the prospect still gets no sales message.
        $this->inbound($business, 'Thanks anyway', self::CHICAGO);
        $this->assertCount($before, $this->sentBodies());
        OutreachFollowUpJob::dispatch($member->id);
        $this->assertCount($before, $this->sentBodies());
    }

    /** @return array<string, array{0: string}> */
    public static function politeRejections(): array
    {
        return array_map(static fn (string $b): array => [$b], [
            "We're fully booked.", "We're booked to the brim.", 'We have more business than we can handle.',
            "We appreciate the offer but we're good", "We aren't taking on any more events.", 'We already have someone handling this.',
            "We're happy with our current situation.", "We don't need more bookings.", "We're at capacity.", "Thanks, but we're all sorted.",
        ]);
    }

    #[DataProvider('politeRejections')]
    public function test_every_indirect_rejection_stops_without_advancing_the_pitch(string $body): void
    {
        [, $business, $member] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);
        $before = count($this->sentBodies());

        $this->inbound($business, $body, self::CHICAGO);

        $this->assertCount($before, $this->sentBodies(), $body);
        $this->assertSame(99, $this->member($member)->stage->value, $body);
    }

    public function test_a_rejection_that_is_really_a_question_is_answered_not_stopped(): void
    {
        [, $business, $member] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);

        $this->inbound($business, 'We already have someone but what do you charge?', self::CHICAGO);

        $this->assertStringStartsWith('Our commission is 9% of booked events.', $this->last());
        $this->assertNotSame(99, $this->member($member)->stage->value);
    }

    public function test_a_rejection_that_keeps_the_door_open_is_held_for_a_person_when_ai_cannot_settle_it(): void
    {
        [$workspace, $business, $member] = $this->scenario(script: ['ai_enabled' => false]);
        $this->inbound($business, 'yes sure', self::CHICAGO);
        $before = count($this->sentBodies());

        $this->inbound($business, "We're fully booked this month but interested in next month.", self::CHICAGO);

        $this->assertCount($before, $this->sentBodies(), 'The pitch is not advanced on a guess.');
        $this->assertSame('uncertain_reply_held', $this->reason($member));
        $this->assertNotSame(99, $this->member($member)->stage->value, 'And the prospect is not written off.');
        $this->assertStringContainsString('Needs a person', (string) ($this->openQuestions($workspace)[0] ?? ''));
    }

    public function test_the_bounded_classifier_may_settle_an_uncertain_reply_but_only_with_a_closed_word(): void
    {
        $ai = $this->useFakeAi();
        $ai->queueResult(AiCompletionResult::success('{"intent":"reject"}', 'fake-model', 20, 4));
        [, $business, $member] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);
        $before = count($this->sentBodies());

        $this->inbound($business, "We're busy right now.", self::CHICAGO);

        $this->assertCount($before, $this->sentBodies());
        $this->assertSame(99, $this->member($member)->stage->value);
        $this->assertSame(1, $ai->callCount());

        // An unusable model answer holds the conversation instead of advancing it.
        $ai->queueResult(AiCompletionResult::success('go ahead and pitch them', 'fake-model', 20, 4));
        [, $business2, $member2] = $this->scenario('12145552000');
        $this->inbound($business2, 'yes sure', '12145552000');
        $before = count($this->sentBodies());
        $this->inbound($business2, "We're busy right now.", '12145552000');
        $this->assertCount($before, $this->sentBodies());
        $this->assertSame('uncertain_reply_held', $this->reason($member2));
    }

    // ------------------------------------------------------------------ 3. scheduling

    public function test_the_screenshot_company_answer_plus_invitation_then_acceptance_offers_a_real_slot_in_the_prospects_timezone(): void
    {
        [, $business, $member] = $this->scenario(self::LA, prospect: ['company_name' => 'Good Days Photobooth Co']);
        $this->openCalendar();
        $this->inbound($business, 'yes sure', self::LA);

        $this->inbound($business, 'What company do you work for?', self::LA);
        $this->assertSame("We're Snap Booth Co. " . self::INVITE, $this->last());
        $before = count($this->sentBodies());

        $this->inbound($business, 'Yes can we chat tomorrow?', self::LA);

        $this->assertCount($before + 1, $this->sentBodies(), 'A scheduling reply is sent.');
        // Tomorrow is Saturday 12-12 in Los Angeles (the inbound is Friday 10:00 PST); the first real open slot that day.
        $this->assertSame('I can do Saturday, Dec 12 at 7:00 AM PST. Does that work?', $this->last());
        $this->assertStringNotContainsString(self::LINK, $this->last());
        $this->assertSame('offered', $this->state($member)['phase']);
        $this->assertSame('2026-12-12T15:00:00Z', $this->state($member)['slot']['start']);
        $this->assertSame([], $this->calendar->booked, 'Nothing is booked, or claimed, before the prospect agrees.');
    }

    public function test_the_screenshot_flow_books_exactly_once_and_ends_the_sales_sequence(): void
    {
        [, $business, $member] = $this->scenario(self::LA, prospect: ['email' => 'owner@gooddays.test']);
        $this->openCalendar();
        $this->invitedVia($business, self::LA);

        $this->inbound($business, 'Yes can we chat tomorrow?', self::LA);
        $this->inbound($business, 'yes', self::LA);

        $this->assertCount(1, $this->calendar->booked);
        $this->assertStringStartsWith("You're booked for Saturday, Dec 12", $this->last());
        $sent = count($this->sentBodies());

        $this->inbound($business, 'great, thanks', self::LA);
        $this->inbound($business, 'yes', self::LA);
        OutreachFollowUpJob::dispatch($member->id);

        $this->assertCount(1, $this->calendar->booked, 'No second appointment.');
        $this->assertCount($sent, $this->sentBodies(), 'No further automated sales message after the booking.');
    }

    /** @return array<string, array{0: string}> */
    public static function acceptancePhrases(): array
    {
        return array_map(static fn (string $b): array => [$b], [
            'Yes can we chat tomorrow?', 'Sure.', "Yeah let's do it.", 'Can you call me tomorrow?', 'Tomorrow afternoon works.',
            "I'm available Friday.", 'What about 3?', 'After 4 would be better.', 'Can we do next week instead?',
            'Give me a call in an hour.', 'Yes, what times do you have?',
        ]);
    }

    #[DataProvider('acceptancePhrases')]
    public function test_natural_acceptances_take_priority_over_faq_and_the_next_sales_step(string $body): void
    {
        [, $business, $member] = $this->scenario(linkStep: true);
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);
        $before = count($this->sentBodies());

        $this->inbound($business, $body, self::CHICAGO);

        $this->assertCount($before + 1, $this->sentBodies(), $body);
        $this->assertStringNotContainsString(self::LINK, $this->last(), 'The calendar link is not the answer to an acceptance: ' . $body);
        $this->assertMatchesRegularExpression('/\b(CST|CDT)\b/', $this->last(), $body);
        $this->assertSame('offered', $this->state($member)['phase'], $body);
        $this->assertSame([], $this->calendar->booked);
        $this->assertSame('scheduling', $this->ledger($member, 'inbound')[count($this->ledger($member, 'inbound')) - 1]->intent);
    }

    public function test_a_burst_of_messages_gets_one_scheduling_reply_and_both_rows_are_consumed(): void
    {
        [, $business, $member] = $this->scenario();
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);
        $before = count($this->sentBodies());

        $this->pend($business, $member, 'Yes');
        $this->inbound($business, 'can we chat tomorrow?', self::CHICAGO);

        $this->assertCount($before + 1, $this->sentBodies());
        $this->assertStringStartsWith('I can do Saturday, Dec 12', $this->last());
        $this->assertSame(['handled', 'handled'], array_map(static fn ($r): string => $r->status, array_slice($this->ledger($member, 'inbound'), -2)));
    }

    public function test_a_time_correction_replaces_the_offer_and_never_books_the_old_one(): void
    {
        [, $business, $member] = $this->scenario(prospect: ['email' => 'owner@maple.test']);
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);
        $this->inbound($business, 'Can we chat tomorrow?', self::CHICAGO);
        $first = $this->state($member)['slot']['start'];

        $this->inbound($business, 'Actually Monday would be better', self::CHICAGO);

        $second = $this->state($member);
        $this->assertNotSame($first, $second['slot']['start']);
        $this->assertStringStartsWith('2026-12-14', $second['slot']['start']);
        $this->assertSame('offered', $second['phase']);
        $this->assertSame([], $this->calendar->booked);
    }

    public function test_a_redelivered_inbound_does_not_send_a_second_scheduling_reply(): void
    {
        [, $business] = $this->scenario();
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);
        $key = $this->inbound($business, 'Can we chat tomorrow?', self::CHICAGO);
        $sent = count($this->sentBodies());

        $this->deliverInbound($business, self::CHICAGO, $key);

        $this->assertCount($sent, $this->sentBodies());
    }

    // ------------------------------------------------------------------ never silently lose an interested prospect

    public function test_when_the_booking_link_is_not_this_apps_calendar_the_accepted_call_gets_the_link_once_and_a_person_is_flagged(): void
    {
        [$workspace, $business, $member] = $this->scenario(self::LA);
        $this->calendar->configured = false;   // e.g. a /book-demo link whose type belongs to the internal Business
        $this->invitedVia($business, self::LA);
        $before = count($this->sentBodies());

        $this->inbound($business, 'Yes can we chat tomorrow?', self::LA);

        $this->assertCount($before + 1, $this->sentBodies());
        $this->assertSame('Happy to set that up. You can pick a time that works for you here: ' . self::LINK, $this->last());
        $this->assertSame('calendar_unavailable', $this->reason($member));
        $this->assertStringContainsString('Call time needs a person', (string) ($this->openQuestions($workspace)[0] ?? ''));
        $this->assertTrue($this->state($member)['fallback_sent']);
        $this->assertSame(3, $this->member($member)->stage->value);

        // A second message does not repeat the link.
        $this->inbound($business, 'Sure', self::LA);
        $this->assertCount($before + 1, $this->sentBodies());
    }

    public function test_with_no_booking_link_at_all_the_prospect_gets_an_honest_handoff_not_silence(): void
    {
        [$workspace, $business, $member] = $this->scenario(script: ['booking_url' => '']);
        $this->calendar->configured = false;
        $this->invitedVia($business, self::CHICAGO);
        $before = count($this->sentBodies());

        $this->inbound($business, 'Yes can we chat tomorrow?', self::CHICAGO);

        $this->assertCount($before + 1, $this->sentBodies());
        $this->assertStringContainsString('passed this to a teammate', $this->last());
        $this->assertStringNotContainsString('http', $this->last());
        $this->assertCount(1, $this->openQuestions($workspace));
    }

    public function test_a_calendar_that_exists_but_cannot_be_booked_hands_off_without_sending_an_unbookable_link(): void
    {
        [$workspace, $business] = $this->scenario();
        $this->calendar->ready = false;   // configured but not bookable right now
        $this->invitedVia($business, self::CHICAGO);

        $this->inbound($business, 'Yes can we chat tomorrow?', self::CHICAGO);

        $this->assertStringContainsString('passed this to a teammate', $this->last());
        $this->assertStringNotContainsString('cal.example', $this->last());
        $this->assertCount(1, $this->openQuestions($workspace));
    }

    public function test_when_the_scripted_sequence_still_sends_the_booking_link_that_flow_is_left_alone(): void
    {
        [, $business] = $this->scenario(linkStep: true);
        $this->calendar->configured = false;
        $this->invitedVia($business, self::CHICAGO);

        $this->inbound($business, 'Yes can we chat tomorrow?', self::CHICAGO);

        $this->assertStringEndsWith('Book a quick call here: ' . self::LINK, $this->last());
    }

    // ------------------------------------------------------------------ respect for the existing switches

    public function test_a_manual_takeover_keeps_every_new_path_quiet(): void
    {
        [, $business, $member] = $this->scenario();
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);
        AgencyProspectCampaignMember::query()->whereKey($member->id)->update(['ai_paused_at' => now()]);   // manual takeover
        $before = count($this->sentBodies());

        $this->inbound($business, 'Yes can we chat tomorrow?', self::CHICAGO);
        $this->inbound($business, "We're busy right now.", self::CHICAGO);

        $this->assertCount($before, $this->sentBodies());
        $this->assertSame([], $this->calendar->booked);
    }

    public function test_an_opener_only_campaign_leaves_rejections_and_scheduling_to_the_owner(): void
    {
        [, $business, $member] = $this->scenario(campaign: ['reply_mode' => AgencyProspectCampaign::REPLY_OPENER_ONLY]);
        $this->openCalendar();

        $this->inbound($business, "We're booked to the brim.", self::CHICAGO);
        $this->inbound($business, 'Yes can we chat tomorrow?', self::CHICAGO);

        $this->assertSame([], $this->sentBodies());
        $this->assertNotSame(99, $this->member($member)->stage->value, 'The bot does not act on a reply the owner is handling.');
    }

    // ------------------------------------------------------------------ diagnostics

    public function test_each_decision_logs_a_content_free_reason_line(): void
    {
        Log::spy();
        [, $business] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);

        $this->inbound($business, "We appreciate the offer but we are booked to the brim. Happy Holidays CaptureBoothNC", self::CHICAGO);

        Log::shouldHaveReceived('info')->withArgs(static function (string $message, array $context = []): bool {
            return $message === 'outreach.decision'
                && ($context['stop'] ?? null) === 'rejected_soft'
                && ($context['action'] ?? null) === 'reject'
                && ($context['reason'] ?? null) === 'rejected'
                && ! str_contains(json_encode($context), 'brim')
                && ! str_contains(json_encode($context), '12145551000');
        })->atLeast()->once();
    }

    public function test_the_read_only_diagnostic_command_explains_the_stop_reason_and_writes_nothing(): void
    {
        [, $business, $member] = $this->scenario(self::LA);
        $this->calendar->configured = false;
        $this->invitedVia($business, self::LA);
        $this->inbound($business, 'Yes can we chat tomorrow?', self::LA);
        $before = [DB::table('agency_prospect_messages')->count(), DB::table('agency_prospect_unanswered_questions')->count(), (string) $this->member($member)->updated_at];

        $this->artisan('outreach:diagnose-conversation', ['phone' => ['+' . self::LA, '+13369378733']])
            ->expectsOutputToContain('scheduling_phase=-')
            ->expectsOutputToContain('likely stop reason:')
            ->expectsOutputToContain('No prospect has this number')
            ->doesntExpectOutputToContain('Yes can we chat tomorrow')
            ->assertSuccessful();

        $this->assertSame($before, [DB::table('agency_prospect_messages')->count(), DB::table('agency_prospect_unanswered_questions')->count(), (string) $this->member($member)->updated_at]);
    }

    /** @return array<string, array{0: string}> */
    public static function repliesThatAreNotRejections(): array
    {
        return array_map(static fn (string $b): array => [$b], [
            'new clients' => 'We are taking on new clients.', 'new bookings' => 'We are accepting new bookings.',
            'asks booked' => 'Are you fully booked?', 'asks capacity' => 'Are you at capacity?', 'good to go' => "We're good to go!",
        ]);
    }

    #[DataProvider('repliesThatAreNotRejections')]
    public function test_positive_wording_and_availability_questions_are_never_stopped(string $body): void
    {
        [, $business, $member] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);

        $this->inbound($business, $body, self::CHICAGO);

        $this->assertNotSame(99, $this->member($member)->stage->value, $body);
        $this->assertNotSame('rejected', $this->reason($member), $body);
    }

    /** @return array<string, array{0: string}> */
    public static function informationRequests(): array
    {
        return array_map(static fn (string $b): array => [$b], [
            'pricing' => 'Can you give me your pricing?', 'info' => 'Could you give me more information?', 'text' => 'Can you text me the details?',
        ]);
    }

    #[DataProvider('informationRequests')]
    public function test_information_requests_after_an_invitation_get_their_approved_answer_not_a_slot(string $body): void
    {
        [, $business, $member] = $this->scenario();
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);

        $this->inbound($business, $body, self::CHICAGO);

        $this->assertSame([], $this->state($member), $body);
        $this->assertStringNotContainsString('CST', $this->last(), $body);
        $this->assertNotSame('scheduling', $this->ledger($member, 'inbound')[count($this->ledger($member, 'inbound')) - 1]->intent, $body);
    }

    public function test_a_genuine_request_to_be_called_still_activates_the_scheduler(): void
    {
        [, $business, $member] = $this->scenario();
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);

        $this->inbound($business, 'Can you give me a call tomorrow?', self::CHICAGO);

        $this->assertSame('offered', $this->state($member)['phase']);
    }

    public function test_a_weak_signal_followed_by_a_question_in_one_burst_is_answered_not_held(): void
    {
        [, $business, $member] = $this->scenario(script: ['ai_enabled' => false]);
        $this->inbound($business, 'yes sure', self::CHICAGO);
        $before = count($this->sentBodies());

        $this->pend($business, $member, "We're busy right now.");
        $this->inbound($business, 'But what do you charge?', self::CHICAGO);

        $this->assertCount($before + 1, $this->sentBodies());
        $this->assertStringStartsWith('Our commission is 9% of booked events.', $this->last());
        $this->assertNotSame('uncertain_reply_held', $this->reason($member));
    }

    public function test_a_soft_no_corrected_in_the_same_burst_is_not_a_rejection(): void
    {
        [, $business, $member] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);

        $this->pend($business, $member, 'No thanks');
        $this->inbound($business, 'sorry, what do you charge?', self::CHICAGO);

        $this->assertNotSame(99, $this->member($member)->stage->value);
        $this->assertStringStartsWith('Our commission is 9% of booked events.', $this->last());
    }

    public function test_a_weak_signal_alone_in_a_burst_is_still_held_when_ai_is_off(): void
    {
        [, $business, $member] = $this->scenario(script: ['ai_enabled' => false]);
        $this->inbound($business, 'yes sure', self::CHICAGO);
        $before = count($this->sentBodies());

        $this->pend($business, $member, "We're busy right now.");
        $this->inbound($business, 'Thanks', self::CHICAGO);

        $this->assertCount($before, $this->sentBodies());
        $this->assertSame('uncertain_reply_held', $this->reason($member));
    }

    public function test_ordinary_when_questions_do_not_activate_the_scheduler_but_meeting_requests_do(): void
    {
        foreach (['When do I pay?', 'When can we cancel?', 'When do you send the leads?'] as $body) {
            [, $business, $member] = $this->scenario();
            $this->openCalendar();
            $this->invitedVia($business, self::CHICAGO);

            $this->inbound($business, $body, self::CHICAGO);

            $this->assertSame([], $this->state($member), $body);
        }

        foreach (['When can we talk?', 'When can we schedule a call?'] as $body) {
            [, $business, $member] = $this->scenario();
            $this->openCalendar();
            $this->invitedVia($business, self::CHICAGO);

            $this->inbound($business, $body, self::CHICAGO);

            $this->assertNotSame([], $this->state($member), $body);
        }
    }

    public function test_explicit_interest_beats_a_capacity_objection_end_to_end(): void
    {
        [, $business, $member] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);

        $this->inbound($business, "We're fully booked this month, but we'd love to learn more.", self::CHICAGO);

        $this->assertNotSame(99, $this->member($member)->stage->value);
    }

    public function test_a_declined_time_is_not_offered_when_the_correction_arrives_in_a_second_message(): void
    {
        [, $business, $member] = $this->scenario();
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);

        $this->pend($business, $member, "I can't talk in an hour.");
        $this->inbound($business, 'Tomorrow at 10am works.', self::CHICAGO);

        $state = $this->state($member);
        $this->assertSame('offered', $state['phase']);
        $this->assertStringContainsString('10:00', Carbon::parse((string) $state['slot']['start'])->setTimezone('America/Chicago')->format('H:i'));
    }

    public function test_an_ai_rejection_is_discarded_when_a_correction_arrives_while_the_model_runs(): void
    {
        [, $business, $member] = $this->scenario();
        $this->inbound($business, 'yes sure', self::CHICAGO);

        $test = $this;
        $stub = new class(app(\App\Library\Ai\AiGateway::class), app(\App\Library\Ai\AiModelRouter::class)) extends \App\Library\AgencyOutreach\OutreachReplyIntentAi {
            public ?\Closure $during = null;

            public function classify(\App\Models\Workspace $workspace, string $body, ?string $lastOutbound, int $inboundMessageId): array
            {
                ($this->during)();

                return ['intent' => 'reject', 'status' => 'ok'];
            }
        };
        $stub->during = fn () => $test->pend($business, $member, 'But what do you charge?');
        $this->app->instance(\App\Library\AgencyOutreach\OutreachReplyIntentAi::class, $stub);

        $this->inbound($business, "We're busy right now.", self::CHICAGO);

        $this->assertNotSame(99, $this->member($member)->stage->value, 'The older verdict must not stop a prospect who has since asked a question.');
    }

    private const SCHEDULING_URL = 'https://app.example.test/book/0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    public function test_scheduling_reads_the_chosen_calendar_while_messages_keep_the_public_link(): void
    {
        [, $business, $member] = $this->scenario(script: ['booking_url' => 'https://motiongrovebooth.com/', 'scheduling_booking_url' => self::SCHEDULING_URL]);
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);

        $this->inbound($business, 'Can you call me tomorrow?', self::CHICAGO);

        $this->assertSame(self::SCHEDULING_URL, $this->calendar->lastResolveUrl);
        $this->assertSame('offered', $this->state($member)['phase']);
        $this->assertStringNotContainsString('/book/', $this->last());
    }

    public function test_without_a_scheduling_calendar_the_public_link_is_read_as_before(): void
    {
        [, $business] = $this->scenario(script: ['booking_url' => 'https://motiongrovebooth.com/']);
        $this->openCalendar();
        $this->invitedVia($business, self::CHICAGO);

        $this->inbound($business, 'Can you call me tomorrow?', self::CHICAGO);

        $this->assertSame('https://motiongrovebooth.com/', $this->calendar->lastResolveUrl);
    }

    public function test_the_fallback_still_sends_the_public_link_never_the_hidden_calendar(): void
    {
        [, $business] = $this->scenario(script: ['booking_url' => 'https://motiongrovebooth.com/', 'scheduling_booking_url' => self::SCHEDULING_URL]);
        $this->calendar->configured = false;
        $this->invitedVia($business, self::CHICAGO);

        $this->inbound($business, 'Can you call me tomorrow?', self::CHICAGO);

        $this->assertStringContainsString('https://motiongrovebooth.com/', $this->last());
        $this->assertStringNotContainsString('/book/', $this->last());
    }

    public function test_a_scheduling_calendar_must_be_an_app_booking_page(): void
    {
        [$workspace] = $this->scenario();

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        OutreachScriptManager::save($workspace, ['scheduling_booking_url' => 'https://motiongrovebooth.com/']);
    }
}
