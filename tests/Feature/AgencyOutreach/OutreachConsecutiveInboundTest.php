<?php

namespace Tests\Feature\AgencyOutreach;

use App\Jobs\Outreach\OutreachRespondJob;
use App\Library\AgencyOutreach\OutreachInboundGroup;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgencyOutreach\Concerns\BuildsOutreachFixtures;
use Tests\TestCase;

/**
 * Consecutive prospect messages inside the reply delay are ONE conversational turn: every unanswered message
 * is read together, oldest first, and answered once. Telnyx is the fake adapter, the queue is faked so the
 * delayed jobs can be inspected and run one at a time, and every write here is sequential.
 */
class OutreachConsecutiveInboundTest extends TestCase
{
    use RefreshDatabase;
    use BuildsOutreachFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOutreach();
        config(['outreach.reply_delay_enabled' => true]);   // phpunit.xml disables pacing for the immediate-reply suites
        config(['queue.default' => 'database']);             // a queue that can defer jobs
        Queue::fake();
    }

    /** @return array{0: Workspace, 1: Business, 2: AgencyProspectCampaignMember, 3: AgencyProspect, 4: AgencyProspectCampaign} */
    private function scenario(array $campaign = [], array $script = []): array
    {
        [, $business, $workspace] = $this->agency();
        $this->saveScript($workspace, $script);
        $campaign = $this->managedCampaign($workspace, $campaign);
        $prospect = $this->prospect($workspace);
        $member = $this->enroll($workspace, $campaign, $prospect, 1);

        return [$workspace, $business, $member, $prospect, $campaign];
    }

    /** Sends each text in order and returns the ledger rows it created. @return list<AgencyProspectMessage> */
    private function burst(Business $business, string ...$texts): array
    {
        $rows = [];

        foreach ($texts as $text) {
            $this->inbound($business, $text);
            $rows[] = AgencyProspectMessage::where('direction', 'inbound')->orderByDesc('id')->firstOrFail();
        }

        return $rows;
    }

    private function respond(AgencyProspectCampaignMember $member, AgencyProspectMessage $inbound): void
    {
        // The job body itself: dispatch_sync would go through the faked queue and never execute.
        app()->call([new OutreachRespondJob($member->id, $inbound->id), 'handle']);
    }

    /** Every queued job fires, in the order the messages arrived, as the delayed queue would. */
    private function respondAll(AgencyProspectCampaignMember $member, array $rows): void
    {
        $this->travel(10)->minutes();

        foreach ($rows as $row) {
            $this->respond($member, $row);
        }
    }

    // ---- the reported case ----------------------------------------------------------------------------------

    public function test_a_burst_inside_the_delay_is_answered_once_from_all_of_it_and_the_apology_changes_nothing(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'How you doing. Yes it is', 'How can we help you.', 'Sorry for the late reply');

        $this->respondAll($member, $rows);

        $this->assertCount(1, $this->sentBodies(), 'One response for the whole burst.');
        $reply = $this->sentBodies()[0];
        $this->assertStringContainsString('Hi, Snap Booth Co here.', $reply, 'The earlier yes still moves the conversation forward.');
        $this->assertStringStartsWith('We get venues photo booth bookings.', $reply, '"How can we help you." is answered by the Agency\'s approved "what we do" answer.');
        $this->assertSame(
            [],
            \App\Models\AgencyProspectUnansweredQuestion::where('campaign_member_id', $member->id)->pluck('question')->all(),
            'The greeting is dropped and the answered question is not queued for the owner.',
        );

        foreach ($rows as $row) {
            $this->assertSame('handled', $row->fresh()->status);
            $this->assertNull($row->fresh()->failure_reason);
        }

        $this->assertSame(1, AgencyProspectMessage::where('campaign_member_id', $member->id)->where('direction', 'outbound')->where('purpose', 'ai_reply')->count());
        $this->assertSame(2, $this->member($member)->stage->value, 'The sequence advanced exactly one step.');
    }

    public function test_an_apology_alone_is_still_a_normal_reply(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'Sorry for the late reply');

        $this->respondAll($member, $rows);

        $this->assertCount(1, $this->sentBodies());
        $this->assertStringContainsString('Hi, Snap Booth Co here.', $this->sentBodies()[0]);
    }

    public function test_questions_are_answered_in_the_order_they_were_asked_across_the_group(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'What do you do exactly?', 'And how much does it cost?', 'thanks');

        $this->respondAll($member, $rows);

        $this->assertCount(1, $this->sentBodies());
        $reply = $this->sentBodies()[0];
        $what = strpos($reply, 'We get venues photo booth bookings.');
        $price = strpos($reply, 'Our commission is 9% of booked events.');
        $this->assertNotFalse($what);
        $this->assertNotFalse($price);
        $this->assertLessThan($price, $what, 'Chronological: the first question is answered first.');
    }

    // ---- who answers, and when ------------------------------------------------------------------------------

    public function test_an_older_job_stands_down_without_consuming_its_message_and_the_newest_job_answers_the_group(): void
    {
        [, $business, $member] = $this->scenario();
        [$first, $second] = $this->burst($business, 'sounds good', 'how much does it cost?');
        $this->travel(10)->minutes();

        $this->respond($member, $first);

        $this->assertSame([], $this->sentBodies(), 'The older job never answers on its own.');
        $this->assertSame('received', $first->fresh()->status, 'Its message is not consumed; the newest responder owns the group.');

        $this->respond($member, $second);

        $this->assertCount(1, $this->sentBodies());
        $this->assertSame('handled', $first->fresh()->status);
        $this->assertSame('handled', $second->fresh()->status);
    }

    public function test_every_job_in_any_order_any_number_of_times_sends_exactly_once(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'sounds good', 'how much does it cost?', 'ok thanks');
        $this->travel(10)->minutes();

        foreach ([2, 0, 1, 2, 2, 0, 1] as $i) {
            $this->respond($member, $rows[$i]);
        }

        $this->assertCount(1, $this->sentBodies());
        $this->assertSame(1, AgencyProspectMessage::where('operation_key', 'outreach:reply:' . $rows[2]->id)->count());
        $this->assertSame(2, $this->member($member)->stage->value, 'Premature sequence advancement: one step for one answered group.');
    }

    public function test_the_newest_message_must_be_due_before_the_group_is_answered(): void
    {
        [, $business, $member] = $this->scenario();
        [$first] = $this->burst($business, 'sounds good');
        $this->travel(10)->minutes();
        [, $second] = [$first, ...$this->burst($business, 'how much does it cost?')];

        $this->respond($member, $second);                                         // the newest is still inside its delay

        $this->assertSame([], $this->sentBodies());
        $this->assertSame('received', $second->fresh()->status);
    }

    public function test_a_message_that_arrives_while_the_reply_is_being_prepared_leaves_the_group_pending(): void
    {
        [, $business, $member] = $this->scenario();
        [$first] = $this->burst($business, 'sounds good');
        $this->travel(10)->minutes();

        // The newer message lands after the job read its group and before it sends.
        $this->app->extend(\App\Library\AgencyOutreach\OutreachReplyComposer::class, function ($composer) use ($business) {
            $this->inbound($business, 'one more thing, how much does it cost?');

            return $composer;
        });

        $this->respond($member, $first);

        $this->assertSame([], $this->sentBodies(), 'Nothing is sent from a stale view of the conversation.');
        $this->assertSame('received', $first->fresh()->status);
    }

    public function test_a_responder_that_finishes_after_a_newer_one_handled_the_group_sends_nothing(): void
    {
        [, $business, $member] = $this->scenario();
        [$first] = $this->burst($business, 'what do you do exactly?');
        $this->travel(10)->minutes();

        // The moment the send pipeline takes the member lock (after composing, before its freshness guard), a newer
        // responder finishes and marks every row of the group handled.
        $fired = false;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$fired, $first) {
            if (! $fired && str_contains($query->sql, 'for update')) {
                $fired = true;
                \Illuminate\Support\Facades\DB::table('agency_prospect_messages')->where('id', $first->id)->update(['status' => 'handled']);
            }
        });

        $this->respond($member, $first);

        $this->assertTrue($fired, 'The race was actually exercised.');
        $this->assertSame([], $this->sentBodies(), 'A stale responder never sends a second reply.');
    }

    public function test_a_booking_deferral_in_an_earlier_message_still_holds_the_booking_step_after_a_trailing_courtesy(): void
    {
        [, $business, $member] = $this->scenario([], ['message_1' => 'Book a quick call here: {{calendar_link}}']);
        $rows = $this->burst($business, 'Before we do that, can I get more of your info and website?', 'Thanks!');

        $this->respondAll($member, $rows);

        $this->assertCount(1, $this->sentBodies());
        $this->assertStringContainsString('See https://snap.example.test for more.', $this->sentBodies()[0], 'The approved answer goes out.');
        $this->assertStringNotContainsString('cal.example.test', $this->sentBodies()[0], 'The booking pitch is held, as the prospect asked.');
    }

    public function test_a_manual_reply_ends_the_turn_so_an_answered_deferral_does_not_hold_the_next_booking_pitch(): void
    {
        [, $business, $member] = $this->scenario([], ['message_1' => 'Book a quick call here: {{calendar_link}}']);
        [$first] = $this->burst($business, 'Before we do that, can I get more of your info and website?');
        $this->travel(2)->seconds();
        $this->ownerRepliesByHand($business, '12025551000', 'Sure, here is our site: https://snap.example.test');
        $this->travel(2)->seconds();
        [$second] = $this->burst($business, 'Yes, let us book');

        $this->respondAll($member, [$first, $second]);

        $this->assertSame('manual_reply_sent', $first->fresh()->failure_reason, 'The message the owner answered is retired, not regrouped.');
        $this->assertCount(1, $this->sentBodies());
        $this->assertStringContainsString('cal.example.test', $this->sentBodies()[0], 'The new message is answered on its own: the booking pitch is not held.');
    }

    // ---- corrections, rejection, STOP, takeover, opener-only -----------------------------------------------

    public function test_a_later_plain_no_overrides_an_earlier_yes_and_is_held_for_the_owner(): void
    {
        [, $business, $member] = $this->scenario([], ['message_1' => 'Great. Can we do a quick call about it?']);
        $rows = $this->burst($business, 'Yes it is', 'no');

        $this->respondAll($member, $rows);

        $this->assertSame([], $this->sentBodies());
        $this->assertSame('negative_reply_held', $rows[1]->fresh()->failure_reason);
        $this->assertSame('handled', $rows[0]->fresh()->status);
        $this->assertSame(1, $this->member($member)->stage->value);
    }

    public function test_a_later_yes_overrides_an_earlier_plain_no(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'no', 'actually yes, sounds good');

        $this->respondAll($member, $rows);

        $this->assertCount(1, $this->sentBodies());
        $this->assertStringContainsString('Hi, Snap Booth Co here.', $this->sentBodies()[0]);
    }

    public function test_a_later_rejection_ends_the_conversation_and_nothing_pending_is_sent(): void
    {
        [, $business, $member, $prospect] = $this->scenario();
        $rows = $this->burst($business, 'sounds good', 'sorry, not interested after all');

        $this->respondAll($member, $rows);

        $this->assertSame([], $this->sentBodies());
        $this->assertSame(99, $this->member($member)->stage->value);
        $this->assertSame('handled', $rows[0]->fresh()->status);
    }

    public function test_stop_anywhere_in_the_burst_is_applied_at_once_and_nothing_is_sent(): void
    {
        [, $business, $member, $prospect] = $this->scenario();
        $rows = $this->burst($business, 'sounds good', 'how much?', 'STOP');

        $this->assertSame('opt_out', $prospect->fresh()->stop_reason, 'Applied immediately, not left to the delay.');
        $this->respondAll($member, $rows);

        $this->assertSame([], $this->sentBodies());
        $this->assertSame(99, $this->member($member)->stage->value);
        foreach ($rows as $row) {
            $this->assertSame('handled', $row->fresh()->status, 'No row of the group is left pending after a stop.');
        }
    }

    public function test_a_manual_reply_during_the_burst_suppresses_the_whole_group(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'sounds good', 'how much does it cost?');
        $this->ownerRepliesByHand($business, '12025551000', 'Hi, it is the owner, call me.');

        $this->respondAll($member, $rows);

        $this->assertSame([], $this->sentBodies());
        foreach ($rows as $row) {
            $this->assertSame('manual_reply_sent', $row->fresh()->failure_reason);
            $this->assertSame('handled', $row->fresh()->status);
        }
    }

    public function test_an_opener_only_campaign_never_replies_to_a_burst(): void
    {
        [, $business, $member] = $this->scenario(['reply_mode' => AgencyProspectCampaign::REPLY_OPENER_ONLY]);
        $rows = $this->burst($business, 'sounds good', 'how much does it cost?');

        $this->respondAll($member, $rows);

        Queue::assertNothingPushed();
        $this->assertSame([], $this->sentBodies());
        foreach ($rows as $row) {
            $this->assertSame('opener_only', $row->fresh()->failure_reason);
        }
    }

    public function test_a_paused_campaign_ends_the_whole_group_with_the_reason(): void
    {
        [, $business, $member, , $campaign] = $this->scenario();
        $rows = $this->burst($business, 'sounds good', 'how much does it cost?');
        $campaign->update(['status' => 'paused']);

        $this->respondAll($member, $rows);

        $this->assertSame([], $this->sentBodies());
        foreach ($rows as $row) {
            $this->assertSame('campaign_not_active', $row->fresh()->failure_reason);
        }
    }

    // ---- the group read itself -----------------------------------------------------------------------------

    public function test_the_group_keeps_chronological_substantive_text_and_drops_only_bare_courtesies(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'How you doing. Yes it is', 'How can we help you.', 'Sorry for the late reply', 'Thanks!');

        $group = OutreachInboundGroup::through($member->id, (int) $member->workspace_id, $rows[3]->id);

        $this->assertSame("How you doing. Yes it is\nHow can we help you.", $group->body());
        $this->assertSame(array_map(fn ($r) => $r->id, $rows), $group->ids());
        $this->assertFalse(OutreachInboundGroup::isCourtesy('Sorry, but we are not interested'));
    }

    public function test_the_scheduling_view_carries_the_substantive_message_with_its_own_timestamp_and_the_leader_id(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'I can do Monday at 3pm');
        $this->travel(2)->minutes();
        $rows = array_merge($rows, $this->burst($business, 'Thanks!'));
        AgencyProspectMessage::whereKey($rows[0]->id)->update(['created_at' => now()->subDays(1)]);

        $view = OutreachInboundGroup::through($member->id, (int) $member->workspace_id, $rows[1]->id)->asSchedulingInbound();

        $this->assertSame($rows[1]->id, $view->id, 'Reply ownership stays with the newest row.');
        $this->assertSame('I can do Monday at 3pm', $view->body);
        $this->assertTrue($view->created_at->equalTo($rows[0]->fresh()->created_at), 'The offered day is read from when "Monday" was written.');
        $this->assertSame('Thanks!', $rows[1]->fresh()->body, 'Nothing is saved onto the real row.');
    }

    // ---- greetings are not questions -----------------------------------------------------------------------

    /** @return list<string> */
    private function unansweredFor(AgencyProspectCampaignMember $member): array
    {
        return \App\Models\AgencyProspectUnansweredQuestion::where('campaign_member_id', $member->id)->orderBy('id')->pluck('question')->all();
    }

    public function test_standalone_greetings_are_not_requests_and_genuine_questions_stay(): void
    {
        foreach (['How you doing.', 'How are you?', 'how are you doing today', 'Hi, how are you', "What's up", 'Hey how r u', 'How is it going?'] as $greeting) {
            $this->assertSame([], \App\Library\AgencyOutreach\OutreachQuestionMatcher::requests($greeting), $greeting);
        }

        $this->assertSame(['How can we help you.'], \App\Library\AgencyOutreach\OutreachQuestionMatcher::requests('How you doing. How can we help you.'));
        $this->assertSame(['How are you set up for weddings?'], \App\Library\AgencyOutreach\OutreachQuestionMatcher::requests('How are you set up for weddings?'));
        $this->assertSame(['what do you charge'], \App\Library\AgencyOutreach\OutreachQuestionMatcher::requests('Hi, how are you doing, what do you charge'));
        $this->assertSame(['What do you charge?'], \App\Library\AgencyOutreach\OutreachQuestionMatcher::requests("How are you? What do you charge?"));
        $this->assertSame(['How does this work?'], \App\Library\AgencyOutreach\OutreachQuestionMatcher::requests('How does this work?'));
    }

    public function test_a_lone_greeting_never_reaches_the_unanswered_queue_but_a_mixed_message_keeps_its_question(): void
    {
        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'How you doing.');
        $this->respondAll($member, $rows);
        $this->assertSame([], $this->unansweredFor($member), 'Small talk is not an unanswered question.');

        $rows = $this->burst($business, 'How are you? What is your cancellation policy?');
        $this->respondAll($member, $rows);
        $this->assertSame(['What is your cancellation policy?'], $this->unansweredFor($member), 'The real question is kept, the greeting is not.');
    }

    public function test_a_delay_apology_with_a_request_appended_is_not_a_courtesy_and_its_question_is_answered(): void
    {
        $this->assertTrue(OutreachInboundGroup::isCourtesy('Sorry for the late reply!'));
        $this->assertTrue(OutreachInboundGroup::isCourtesy('so sorry for getting back to you so late'));
        $this->assertTrue(OutreachInboundGroup::isCourtesy('Thanks so much'));
        $this->assertFalse(OutreachInboundGroup::isCourtesy('Sorry for the late reply, how much does it cost'));
        $this->assertFalse(OutreachInboundGroup::isCourtesy('Sorry for the delay, call me tomorrow at 5'));
        $this->assertFalse(OutreachInboundGroup::isCourtesy('Sorry for the late reply, wrong number'));
        $this->assertFalse(OutreachInboundGroup::isCourtesy('Thanks, not interested'));

        [, $business, $member] = $this->scenario();
        $rows = $this->burst($business, 'What do you do?', 'Sorry for the late reply, how much does it cost');
        $this->respondAll($member, $rows);

        $this->assertCount(1, $this->sentBodies());
        $this->assertStringContainsString('We get venues photo booth bookings.', $this->sentBodies()[0]);
        $this->assertStringContainsString('Our commission is 9% of booked events.', $this->sentBodies()[0], 'The appended pricing question is answered, not discarded.');
    }

    // ---- a recorded inbound whose job was lost ------------------------------------------------------------

    /** The first run records the deploy baseline; only messages recorded after it can ever be recovered. */
    private function armRecovery(): void
    {
        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);
        $this->travel(1)->seconds();
    }

    private function jobIds(OutreachRespondJob $job): array
    {
        return (fn () => [$this->campaignMemberId, $this->inboundMessageId])->call($job);
    }

    public function test_recovery_requeues_only_the_newest_overdue_message_of_a_conversation_and_is_idempotent(): void
    {
        [, $business, $member] = $this->scenario();
        $this->armRecovery();
        $rows = $this->burst($business, 'sounds good', 'how much does it cost?');
        Queue::fake();                                                        // the delayed jobs were lost

        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);
        Queue::assertNothingPushed();                                         // not overdue yet

        $this->travel(10)->minutes();
        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);
        Queue::assertPushed(OutreachRespondJob::class, 1);
        $this->assertSame([$member->id, $rows[1]->id], $this->jobIds(Queue::pushed(OutreachRespondJob::class)->first()));

        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);
        Queue::assertPushed(OutreachRespondJob::class, 1);                    // throttled, not re-queued every minute

        $this->respond($member, $rows[1]);
        $this->respond($member, $rows[1]);
        $this->respond($member, $rows[0]);

        $this->assertCount(1, $this->sentBodies(), 'Recovery plus duplicates still send once.');
    }

    public function test_deploying_recovery_never_reactivates_a_conversation_that_was_already_pending(): void
    {
        [, $business, $member] = $this->scenario();
        $this->burst($business, 'sounds good');                               // pending BEFORE the command ever ran (a historical, lost job)
        Queue::fake();
        $this->travel(2)->minutes();

        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);   // the first run after deployment
        $this->travel(10)->minutes();
        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);

        Queue::assertNothingPushed();
        $this->assertSame([], $this->sentBodies());
    }

    public function test_recovery_ignores_handled_stopped_and_old_conversations(): void
    {
        [, $business, $member] = $this->scenario();
        $this->armRecovery();
        $this->respondAll($member, $this->burst($business, 'sounds good'));   // answered
        $this->assertCount(1, $this->sentBodies());
        $this->burst($business, 'STOP');
        Queue::fake();
        $this->travel(10)->minutes();

        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);
        Queue::assertNothingPushed();

        $this->travel(3)->days();
        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);
        Queue::assertNothingPushed();
    }

    public function test_a_recovered_job_still_honours_manual_takeover_and_campaign_eligibility(): void
    {
        [, $business, $member, , $campaign] = $this->scenario();
        $this->armRecovery();
        $rows = $this->burst($business, 'sounds good');
        $this->ownerRepliesByHand($business, '12025551000', 'Hi, it is the owner, call me.');
        Queue::fake();
        $this->travel(10)->minutes();

        $this->artisan('outreach:recover-pending-replies')->assertExitCode(0);
        Queue::assertPushed(OutreachRespondJob::class, 1);
        $this->respond($member, $rows[0]);

        $this->assertSame([], $this->sentBodies());
        $this->assertSame('manual_reply_sent', $rows[0]->fresh()->failure_reason);

        $other = $this->burst($business, 'how much does it cost?');
        $campaign->update(['status' => 'paused']);
        $this->travel(10)->minutes();
        $this->respond($member, $other[0]);

        $this->assertSame([], $this->sentBodies());
        $this->assertSame('campaign_not_active', $other[0]->fresh()->failure_reason);
    }

    public function test_the_recovery_limit_counts_real_dispatches_not_throttled_or_already_claimed_rows(): void
    {
        [$workspace, $business, $member] = $this->scenario();
        $second = $this->enroll($workspace, AgencyProspectCampaign::where('workspace_id', $workspace->id)->firstOrFail(), $this->prospect($workspace, '12025552000'), 1);
        $third = $this->enroll($workspace, AgencyProspectCampaign::where('workspace_id', $workspace->id)->firstOrFail(), $this->prospect($workspace, '12025553000'), 1);
        $this->armRecovery();
        $this->inbound($business, 'sounds good');
        $this->inbound($business, 'sounds good', '12025552000');
        $this->inbound($business, 'sounds good', '12025553000');
        Queue::fake();
        $this->travel(10)->minutes();

        // The first member's reply is already claimed (an interrupted run): it must never occupy the batch.
        $claimed = AgencyProspectMessage::where('campaign_member_id', $member->id)->where('direction', 'inbound')->firstOrFail();
        AgencyProspectMessage::create([
            'workspace_id' => $member->workspace_id, 'campaign_member_id' => $member->id, 'direction' => 'outbound',
            'operation_key' => 'outreach:reply:' . $claimed->id, 'body' => 'x', 'status' => 'pending',
        ]);

        $this->artisan('outreach:recover-pending-replies --limit=1')->assertExitCode(0);
        Queue::assertPushed(OutreachRespondJob::class, 1);
        $this->assertSame($second->id, $this->jobIds(Queue::pushed(OutreachRespondJob::class)->first())[0]);

        $this->artisan('outreach:recover-pending-replies --limit=1')->assertExitCode(0);   // the throttled one is scanned past
        Queue::assertPushed(OutreachRespondJob::class, 2);
        $this->assertSame($third->id, $this->jobIds(Queue::pushed(OutreachRespondJob::class)->last())[0]);

        $this->artisan('outreach:recover-pending-replies --limit=1')->assertExitCode(0);
        Queue::assertPushed(OutreachRespondJob::class, 2);
    }
}
