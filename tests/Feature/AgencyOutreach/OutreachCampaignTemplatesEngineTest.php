<?php

namespace Tests\Feature\AgencyOutreach;

use App\Jobs\Outreach\OutreachFollowUpJob;
use App\Jobs\Outreach\OutreachInitialSendJob;
use App\Jobs\Outreach\OutreachRespondJob;
use App\Library\AgencyOutreach\OutreachManualStepFollowUp;
use App\Library\AgencyOutreach\OutreachQuestionMatcher;
use App\Library\AgencyOutreach\OutreachScript;
use App\Library\AgencyOutreach\OutreachSendPipeline;
use App\Library\AgencyOutreach\OutreachSendPlan;
use App\Library\AgencyOutreach\OutreachSequence;
use App\Library\AgencyOutreach\OutreachTemplateManager;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectMessage;
use App\Models\ChatBox;
use App\Models\ChatBoxMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\AgencyOutreach\Concerns\BuildsOutreachFixtures;
use Tests\TestCase;

/**
 * Per-campaign message copies and the opener-only reply mode, through the real send core
 * (only the provider and the model are doubles).
 */
class OutreachCampaignTemplatesEngineTest extends TestCase
{
    use RefreshDatabase;
    use BuildsOutreachFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOutreach();
    }

    /** The real matcher, counting every entry point the responder can use. */
    private function countingMatcher(): OutreachQuestionMatcher
    {
        $matcher = new class($this->app->make(\App\Library\Ai\AiGateway::class), $this->app->make(\App\Library\Ai\AiModelRouter::class)) extends OutreachQuestionMatcher {
            public int $calls = 0;

            public function match(\App\Library\AgencyOutreach\OutreachFaq $faq, string $body, ?int $campaignId): \App\Library\AgencyOutreach\OutreachAnswerPlan
            {
                $this->calls++;

                return parent::match($faq, $body, $campaignId);
            }

            public function resolveWithAi(\App\Library\AgencyOutreach\OutreachAnswerPlan $plan, \App\Library\AgencyOutreach\OutreachFaq $faq, \App\Models\Workspace $workspace, string $body, ?int $campaignId, int $inboundMessageId): \App\Library\AgencyOutreach\OutreachAnswerPlan
            {
                $this->calls++;

                return parent::resolveWithAi($plan, $faq, $workspace, $body, $campaignId, $inboundMessageId);
            }
        };
        $this->app->instance(OutreachQuestionMatcher::class, $matcher);

        return $matcher;
    }

    private function openerOnlyCampaign($workspace): AgencyProspectCampaign
    {
        return $this->managedCampaign($workspace, [
            'name' => 'Opener only',
            'reply_mode' => AgencyProspectCampaign::REPLY_OPENER_ONLY,
            'opening_message' => 'Hi {{prospect.first_name}}, quick intro from {{agency.name}}.',
            'script_snapshot' => OutreachTemplateManager::snapshotOf(OutreachTemplateManager::currentSettings($workspace)),
        ]);
    }

    public function test_an_existing_campaign_without_a_copy_keeps_following_the_workspace_script(): void
    {
        [, $business, $workspace] = $this->agency();
        $this->saveScript($workspace);
        $campaign = $this->managedCampaign($workspace);
        $member = $this->enroll($workspace, $campaign, $this->prospect($workspace), 4);
        $member->update(['followup_at' => now()->subHour(), 'booking_link_sent_at' => now()->subDay()]);

        $this->assertNull($campaign->fresh()->script_snapshot);
        $this->assertSame(AgencyProspectCampaign::REPLY_AUTOMATED, $campaign->fresh()->reply_mode);

        // Editing the Workspace script still changes what a pre-template campaign sends (unchanged behaviour).
        $this->saveScript($workspace, ['followup_message' => 'Workspace follow-up wording.']);

        OutreachFollowUpJob::dispatch($member->id);

        $this->assertSame(['Workspace follow-up wording.'], $this->sentBodies());
        $this->assertSame('automated', $campaign->fresh()->reply_mode);
    }

    public function test_two_campaigns_with_different_scripts_do_not_affect_each_other_or_later_workspace_edits(): void
    {
        [, , $workspace] = $this->agency();
        $this->saveScript($workspace);

        $settings = OutreachTemplateManager::currentSettings($workspace);
        $a = $this->managedCampaign($workspace, ['name' => 'A', 'script_snapshot' => OutreachTemplateManager::snapshotOf(['followup_message' => 'Follow-up from template A.'] + $settings)]);
        $b = $this->managedCampaign($workspace, ['name' => 'B', 'script_snapshot' => OutreachTemplateManager::snapshotOf(['followup_message' => 'Follow-up from template B.'] + $settings)]);

        $memberA = $this->enroll($workspace, $a, $this->prospect($workspace, '12025551001'), 4);
        $memberB = $this->enroll($workspace, $b, $this->prospect($workspace, '12025551002'), 4);

        foreach ([$memberA, $memberB] as $m) {
            $m->update(['followup_at' => now()->subHour(), 'booking_link_sent_at' => now()->subDay()]);
        }

        // The Workspace script changes after launch: neither campaign follows it.
        $this->saveScript($workspace, ['followup_message' => 'Workspace changed later.']);

        $this->assertStringContainsString('template A', OutreachSequence::forCampaign($workspace, $a)->steps()[3]['body']);
        $this->assertStringContainsString('template B', OutreachSequence::forCampaign($workspace, $b)->steps()[3]['body']);
        $this->assertSame('Workspace changed later.', OutreachScript::forWorkspace($workspace)->get('followup_message'));

        OutreachFollowUpJob::dispatch($memberA->id);
        OutreachFollowUpJob::dispatch($memberB->id);

        $this->assertEqualsCanonicalizing(['Follow-up from template A.', 'Follow-up from template B.'], $this->sentBodies());
    }

    public function test_opener_only_sends_one_opener_then_nothing_automated_and_leaves_replies_unread_for_the_owner(): void
    {
        $ai = $this->useFakeAi();
        $matcher = $this->countingMatcher();

        [, $business, $workspace] = $this->agency();
        $this->saveScript($workspace);
        $campaign = $this->openerOnlyCampaign($workspace);
        $member = $this->enroll($workspace, $campaign, $this->prospect($workspace));

        // A queue retry of the opener job must not send a second text.
        OutreachInitialSendJob::dispatch($member->id);
        OutreachInitialSendJob::dispatch($member->id);

        $this->assertSame(['Hi Dana, quick intro from Snap Booth Co.'], $this->sentBodies());
        $this->assertNull($this->member($member)->followup_at, 'Opener-only never arms a follow-up timer.');

        // A pricing question arrives: recorded, unread in Conversations, answered by nobody automatically.
        $this->inbound($business, 'How much does this cost?');

        $box = ChatBox::query()->where('business_id', $business->id)->where('to', '12025551000')->sole();
        $this->assertGreaterThanOrEqual(1, (int) $box->notification, 'The reply is unread in the existing inbox.');
        $this->assertSame($box->id, $this->member($member)->chat_box_id);

        $inbound = $this->ledger($member, 'inbound')[0];
        $this->assertSame('handled', $inbound->status);
        $this->assertCount(1, $this->fakeAdapter->sentRequests);

        // A delayed/retried respond job for that reply still does nothing.
        OutreachRespondJob::dispatch($member->id, $inbound->id);
        OutreachRespondJob::dispatch($member->id, $inbound->id);

        // Time passes beyond any follow-up window; the sweeper and a queued follow-up job both find nothing to send.
        $member->update(['followup_at' => now()->subHour(), 'followup_sent_at' => null, 'followup_cancelled_at' => null]);
        $this->travel(5)->days();
        Artisan::call('outreach:dispatch-due-followups');
        OutreachFollowUpJob::dispatch($member->id);

        $this->assertCount(1, $this->fakeAdapter->sentRequests, 'Zero automated sends after the opener.');
        $this->assertSame(0, $matcher->calls, 'The approved-answer matcher is never called.');
        $this->assertCount(0, $ai->requests(), 'No AI call is made.');
        $this->assertSame([], array_filter($this->ledger($member, 'outbound'), fn ($m) => $m->purpose !== AgencyProspectMessage::PURPOSE_INITIAL));

        // The owner replies personally: it is recorded, does not arm any timer, and automation stays off.
        $this->ownerRepliesByHand($business, '12025551000', 'Hi Dana, pricing depends on the venue. Free to talk?');
        $manual = ChatBoxMessage::query()->where('box_id', $box->id)->where('direction', 'outgoing')->latest('id')->firstOrFail();
        DB::table('chat_box_messages')->where('id', $manual->id)->update(['send_status' => 'sent']);
        $before = $this->member($member);
        $this->assertNotNull($before->followup_cancelled_at, 'The stale timer was closed, not sent.');
        app(OutreachManualStepFollowUp::class)->reconcile((int) $manual->id);

        $after = $this->member($member);
        $this->assertEquals($before->followup_at, $after->followup_at, 'A manual reply never arms a new timer.');
        $this->assertNotNull($after->followup_cancelled_at);
        $this->assertNull($after->followup_sent_at);

        $this->inbound($business, 'Sure, call me');
        Artisan::call('outreach:dispatch-due-followups');

        $this->assertCount(1, $this->fakeAdapter->sentRequests);
        $this->assertSame(0, $matcher->calls);
        $this->assertCount(0, $ai->requests());
    }

    public function test_the_send_pipeline_refuses_every_non_opener_plan_for_an_opener_only_campaign(): void
    {
        [, , $workspace] = $this->agency();
        $this->saveScript($workspace);
        $campaign = $this->openerOnlyCampaign($workspace);
        $member = $this->enroll($workspace, $campaign, $this->prospect($workspace), 2);

        foreach ([AgencyProspectMessage::PURPOSE_AI_REPLY, AgencyProspectMessage::PURPOSE_FOLLOWUP] as $purpose) {
            $result = app(OutreachSendPipeline::class)->run($member->id, new OutreachSendPlan(
                operationKey: 'outreach:test:' . $purpose,
                body: 'Automated text that must never go out.',
                source: AgencyProspectMessage::SOURCE_FOLLOWUP,
                purpose: $purpose,
                stageFrom: 2,
                stageTo: 2,
                scriptVersion: 1,
            ));

            $this->assertSame('opener_only_mode', $result->skipReason);
        }

        $this->assertSame([], $this->sentBodies());
    }

    public function test_an_opt_out_is_still_applied_in_opener_only_mode(): void
    {
        [, $business, $workspace] = $this->agency();
        $this->saveScript($workspace);
        $campaign = $this->openerOnlyCampaign($workspace);
        $member = $this->enroll($workspace, $campaign, $this->prospect($workspace));

        OutreachInitialSendJob::dispatch($member->id);
        $this->inbound($business, 'Please stop texting me');

        $this->assertSame(99, $this->member($member)->stage->value);
        $this->assertCount(1, $this->fakeAdapter->sentRequests);
    }

    public function test_a_reply_sent_through_the_conversations_send_action_is_the_only_text_after_the_opener(): void
    {
        $ai = $this->useFakeAi();
        $matcher = $this->countingMatcher();

        [$customer, $business, $workspace] = $this->agency();
        $this->saveScript($workspace);
        $campaign = $this->openerOnlyCampaign($workspace);
        $member = $this->enroll($workspace, $campaign, $this->prospect($workspace));

        OutreachInitialSendJob::dispatch($member->id);
        $this->inbound($business, 'How much does this cost?');
        $this->assertCount(1, $this->fakeAdapter->sentRequests, 'Only the opener so far.');

        $box = ChatBox::query()->where('business_id', $business->id)->where('to', '12025551000')->sole();
        $this->assertGreaterThanOrEqual(1, (int) $box->notification);

        // The owner answers from Conversations: the real reply action, the fake transport.
        $this->authenticateAsCustomer($customer, ['chat_box']);
        $this->postJson(route('customer.workspaces.businesses.conversations.reply', [$workspace->uid, $business->uid, $box->uid]), [
            'message' => 'Hi Dana, pricing depends on the venue. Free for a quick call?',
            'idempotency_token' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertJson(['status' => 'success']);

        $bodies = $this->sentBodies();
        $this->assertCount(2, $bodies, 'The opener plus exactly one owner-authored reply.');
        $this->assertSame('Hi Dana, pricing depends on the venue. Free for a quick call?', $bodies[1]);

        $sent = DB::table('chat_box_messages')->where('box_id', $box->id)->where('direction', 'outgoing')->where('send_status', 'sent')
            ->where('message', $bodies[1])->count();
        $this->assertSame(1, $sent);

        // Past every follow-up window: sweeper, a queued follow-up, a retried responder - nothing automated goes out.
        $inbound = $this->ledger($member, 'inbound')[0];
        $this->travel(10)->days();
        Artisan::call('outreach:dispatch-due-followups');
        OutreachFollowUpJob::dispatch($member->id);
        OutreachRespondJob::dispatch($member->id, $inbound->id);
        $this->inbound($business, 'ok, call me tomorrow');

        $this->assertCount(2, $this->fakeAdapter->sentRequests);
        $this->assertNull($this->member($member)->followup_at, 'The manual reply armed no timer.');
        $this->assertSame(0, $matcher->calls);
        $this->assertCount(0, $ai->requests());
        $this->assertSame(1, count($this->ledger($member, 'outbound')), 'Only the opener is an automated send.');
    }
}
