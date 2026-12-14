<?php

namespace Tests\Feature\AgencyOutreach;

use App\Jobs\Outreach\OutreachDeferredSendJob;
use App\Jobs\Outreach\OutreachInitialSendJob;
use App\Jobs\Outreach\OutreachRespondJob;
use App\Library\AgencyOutreach\OutreachCampaignDiagnostics;
use App\Library\AgencyOutreach\OutreachSendBudget;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgencyOutreach\Concerns\BuildsOutreachFixtures;
use Tests\TestCase;

/**
 * One shared, atomic outbound budget per sending number: spacing, an opener cap that never
 * touches replies, manual priority, deferral that keeps the idempotency key, and a full
 * re-check before the deferred send. Telnyx is the fake adapter; time is frozen and advanced.
 */
class OutreachSendPacingTest extends TestCase
{
    use RefreshDatabase;
    use BuildsOutreachFixtures;

    private const P1 = '12025551000';
    private const P2 = '12025552000';
    private const P3 = '12025553000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOutreach();
        config([
            'outreach.send_pacing.enabled' => true,
            'queue.default' => 'database',                 // phpunit uses sync, which cannot defer
            'outreach.reply_delay_enabled' => false,       // isolate pacing from the conversational delay
        ]);
        $this->freezeTime();
        Queue::fake();
    }

    /** @return array{0: Workspace, 1: Business, 2: AgencyProspectCampaign} */
    private function agencyWithCampaign(): array
    {
        [, $business, $workspace] = $this->agency();
        $this->saveScript($workspace);

        return [$workspace, $business, $this->managedCampaign($workspace, ['name' => 'First'])];
    }

    private function member(Workspace $workspace, AgencyProspectCampaign $campaign, string $phone): AgencyProspectCampaignMember
    {
        return $this->enroll($workspace, $campaign, $this->prospect($workspace, $phone), 1);
    }

    /** The prospect writes; the responder runs (the queue is faked, so it is invoked directly). */
    private function reply(Business $business, AgencyProspectCampaignMember $member, string $phone, string $body = 'sounds good'): AgencyProspectMessage
    {
        $this->inbound($business, $body, $phone);
        $inbound = AgencyProspectMessage::where('campaign_member_id', $member->id)->where('direction', 'inbound')->orderByDesc('id')->firstOrFail();
        app()->call([new OutreachRespondJob($member->id, $inbound->id), 'handle']);

        return $inbound;
    }

    private function outboundRow(AgencyProspectCampaignMember $member): AgencyProspectMessage
    {
        return AgencyProspectMessage::where('campaign_member_id', $member->id)->where('direction', 'outbound')->orderByDesc('id')->firstOrFail();
    }

    private function runDeferred(AgencyProspectMessage $row): void
    {
        app()->call([new OutreachDeferredSendJob($row->id), 'handle']);
    }

    private function opener(AgencyProspectCampaignMember $member): void
    {
        app()->call([new OutreachInitialSendJob($member->id), 'handle']);
    }

    // ---- shared across campaigns, exact boundary ---------------------------------------------------------------

    public function test_campaigns_on_the_same_sending_number_share_one_budget_and_a_deferred_send_keeps_its_key(): void
    {
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $c2 = $this->managedCampaign($workspace, ['name' => 'Second']);
        $m1 = $this->member($workspace, $c1, self::P1);
        $m2 = $this->member($workspace, $c2, self::P2);

        $inbound1 = $this->reply($business, $m1, self::P1);
        $inbound2 = $this->reply($business, $m2, self::P2);                              // same second, other campaign

        $this->assertCount(1, $this->sentBodies(), 'Only one text this second on this number.');
        $row = $this->outboundRow($m2);
        $this->assertSame('paused', $row->status, 'Deferred, not failed and not sent.');
        $this->assertSame('rate_limited', $row->failure_reason);
        $this->assertNull($row->sent_at);
        $this->assertSame('outreach:reply:' . $inbound2->id, $row->operation_key, 'The idempotency key is kept.');
        $this->assertSame(1, $this->member2Stage($m2), 'Nothing is recorded as delivered: the stage did not move.');
        $this->assertNull($m2->fresh()->sequence_sent_ids, 'No step is recorded as delivered.');
        $this->assertGreaterThan(now()->timestamp, $row->deferred_until->timestamp);
        Queue::assertPushed(OutreachDeferredSendJob::class, fn ($job) => $job->delay !== null);

        $this->assertSame('handled', $inbound2->fresh()->status);
        $this->assertNull($inbound2->fresh()->failure_reason, 'A deferral is not reported as silence.');
    }

    private function member2Stage(AgencyProspectCampaignMember $member): int
    {
        return $member->fresh()->stage->value;
    }

    public function test_the_rate_boundary_is_exactly_ten_seconds(): void
    {
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $c1, self::P1);
        $m2 = $this->member($workspace, $c1, self::P2);
        $this->reply($business, $m1, self::P1);                                          // granted at t0
        $this->reply($business, $m2, self::P2);                                          // deferred
        $row = $this->outboundRow($m2);

        $this->travel(9)->seconds();
        $this->runDeferred($row);
        $this->assertCount(1, $this->sentBodies(), 'Nine seconds later it is still too early.');
        $this->assertSame('paused', $row->fresh()->status);

        $this->travel(1)->seconds();                                                     // exactly t0 + 10
        $this->runDeferred($row);
        $this->assertCount(2, $this->sentBodies());
        $this->assertSame('sent', $row->fresh()->status);
        $this->assertNotNull($row->fresh()->sent_at);
        $this->assertSame(2, $m2->fresh()->stage->value, 'Only now does the conversation move on.');
    }

    // ---- replays and duplicate runs -----------------------------------------------------------------------------

    public function test_replays_and_duplicate_deferred_runs_send_exactly_once(): void
    {
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $c1, self::P1);
        $m2 = $this->member($workspace, $c1, self::P2);
        $this->reply($business, $m1, self::P1);
        $inbound2 = $this->reply($business, $m2, self::P2);                              // deferred
        $row = $this->outboundRow($m2);

        app()->call([new OutreachRespondJob($m2->id, $inbound2->id), 'handle']);        // duplicate respond job
        $this->assertSame(1, AgencyProspectMessage::where('operation_key', 'outreach:reply:' . $inbound2->id)->count());

        $this->travel(10)->seconds();
        $this->runDeferred($row);
        $this->runDeferred($row);
        $this->runDeferred($row);

        $this->assertCount(2, $this->sentBodies(), 'One reply per conversation, once.');
        $this->assertSame(1, AgencyProspectMessage::where('operation_key', 'outreach:reply:' . $inbound2->id)->count());
    }

    // ---- manual priority ----------------------------------------------------------------------------------------------

    public function test_a_manual_message_consumes_the_budget_and_automatic_sends_wait_behind_it(): void
    {
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $c1, self::P1);
        $m2 = $this->member($workspace, $c1, self::P2);
        $this->reply($business, $m1, self::P1);                                          // t0
        $this->reply($business, $m2, self::P2);                                          // deferred
        $row = $this->outboundRow($m2);

        $this->travel(5)->seconds();
        DB::table('business_messaging_operations')->insert([                              // the owner texts by hand at t0+5
            'business_id' => $business->id, 'transport_mode' => 'managed', 'provider' => 'telnyx', 'direction' => 'outbound',
            'message_type' => 'sms', 'operation_key' => 'manual:1', 'status' => 'accepted',
            'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->travel(5)->seconds();                                                     // t0+10: free by Outreach's own clock, not by the manual send
        $this->runDeferred($row);
        $this->assertCount(1, $this->sentBodies(), 'It waits behind the manual message.');

        $this->travel(5)->seconds();                                                     // t0+15 = manual + 10
        $this->runDeferred($row);
        $this->assertCount(2, $this->sentBodies());
    }

    public function test_openers_wait_behind_a_deferred_reply_and_replies_go_first(): void
    {
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $c2 = $this->managedCampaign($workspace, ['name' => 'Bulk']);
        $m1 = $this->member($workspace, $c1, self::P1);
        $m2 = $this->member($workspace, $c1, self::P2);
        $m3 = $this->member($workspace, $c2, self::P3);
        $this->reply($business, $m1, self::P1);                                          // t0
        $this->reply($business, $m2, self::P2);                                          // reply deferred
        $reply = $this->outboundRow($m2);

        $this->travel(10)->seconds();                                                    // the slot is free
        $this->opener($m3);                                                               // ... but a reply is waiting
        $opener = $this->outboundRow($m3);
        $this->assertSame('paused', $opener->status);
        $this->assertSame('rate_limited', $opener->failure_reason);
        $this->assertCount(1, $this->sentBodies(), 'The opener did not jump the queue.');

        $this->runDeferred($reply);                                                       // the reply takes the slot
        $this->assertCount(2, $this->sentBodies());
        $this->assertSame('sent', $reply->fresh()->status);

        $this->travel(10)->seconds();
        $this->runDeferred($opener);                                                      // now nothing higher is waiting
        $this->assertCount(3, $this->sentBodies());
        $this->assertSame('outreach:opener:' . $m3->id, $opener->fresh()->operation_key);
    }

    // ---- the opener cap ---------------------------------------------------------------------------------------------------

    public function test_the_opener_cap_defers_new_conversations_but_never_replies(): void
    {
        config(['outreach.send_pacing.opener_daily_cap' => 2]);
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $openers = [$this->member($workspace, $c1, self::P1), $this->member($workspace, $c1, self::P2), $this->member($workspace, $c1, self::P3)];
        $existing = $this->member($workspace, $c1, '12025554000');

        foreach ($openers as $m) {
            $this->opener($m);
            $this->travel(10)->seconds();                                                 // keep spacing out of this test
        }

        $this->assertCount(2, $this->sentBodies(), 'Two openers fit in the day.');
        $third = $this->outboundRow($openers[2]);
        $this->assertSame('paused', $third->status);
        $this->assertSame('opener_daily_cap', $third->failure_reason);
        $first = AgencyProspectMessage::where('campaign_member_id', $openers[0]->id)->first();
        $this->assertEqualsWithDelta($first->created_at->copy()->addDay()->timestamp, $third->deferred_until->timestamp, 10 + 3, 'It is retried when the oldest opener leaves the 24h window.');

        $this->reply($business, $existing, '12025554000');                                // a reply to an existing conversation
        $this->assertCount(3, $this->sentBodies(), 'The cap never blocks a legitimate reply.');
    }

    // ---- stricter limits ------------------------------------------------------------------------------------------------------

    public function test_a_stricter_campaign_interval_and_a_provider_floor_both_apply(): void
    {
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $c1->update(['min_send_interval_seconds' => 30]);
        $m1 = $this->member($workspace, $c1, self::P1);
        $c2 = $this->managedCampaign($workspace, ['name' => 'Other']);
        $m2 = $this->member($workspace, $c2, self::P2);

        $this->reply($business, $m1, self::P1);                                          // spaced by the campaign's own 30s
        $this->travel(10)->seconds();
        $this->reply($business, $m2, self::P2);
        $this->assertCount(1, $this->sentBodies(), 'Ten seconds is not enough after a send from the stricter campaign.');

        $row = $this->outboundRow($m2);
        $this->travel(19)->seconds();
        $this->runDeferred($row);
        $this->assertCount(1, $this->sentBodies());
        $this->travel(1)->seconds();                                                     // t0 + 30
        $this->runDeferred($row);
        $this->assertCount(2, $this->sentBodies());

        // A provider floor of 45s now dominates the default 10s and the campaign's 30s is irrelevant for the other campaign.
        config(['outreach.send_pacing.provider_min_interval_seconds' => ['managed' => 45]]);
        $m3 = $this->member($workspace, $c2, self::P3);
        $this->reply($business, $m3, self::P3);
        $this->travel(40)->seconds();
        $row3 = $this->outboundRow($m3);
        $this->runDeferred($row3);
        $this->assertSame('paused', $row3->fresh()->status, 'Inside the provider floor.');
        $this->travel(5)->seconds();
        $this->runDeferred($row3);
        $this->assertSame('sent', $row3->fresh()->status);
    }

    // ---- everything is re-checked before the deferred send -----------------------------------------------------------

    private function deferredReply(): array
    {
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $c1, self::P1);
        $m2 = $this->member($workspace, $c1, self::P2);
        $this->reply($business, $m1, self::P1);
        $inbound = $this->reply($business, $m2, self::P2);

        return [$business, $c1, $m2, $inbound, $this->outboundRow($m2), $m2->prospect];
    }

    public function test_a_stop_while_deferred_prevents_the_send(): void
    {
        [$business, , $m2, , $row] = $this->deferredReply();
        $this->inbound($business, 'STOP', self::P2);                                     // opt-out is applied at once
        $this->travel(10)->seconds();

        $this->runDeferred($row);

        $this->assertCount(1, $this->sentBodies());
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertSame(99, $m2->fresh()->stage->value);
    }

    public function test_a_newer_message_replaces_the_deferred_reply(): void
    {
        [$business, , $m2, , $row] = $this->deferredReply();
        $this->inbound($business, 'actually how much is it?', self::P2);
        $this->travel(10)->seconds();

        $this->runDeferred($row);

        $this->assertCount(1, $this->sentBodies(), 'The stale reply is not sent.');
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertSame('superseded_by_newer_inbound', $row->fresh()->failure_reason);
    }

    public function test_a_manual_reply_or_a_paused_campaign_while_deferred_prevents_the_send(): void
    {
        [$business, $campaign, , , $row] = $this->deferredReply();
        $this->ownerRepliesByHand($business, self::P2, 'Hi, it is the owner.');
        $this->travel(10)->seconds();
        $this->runDeferred($row);
        $this->assertCount(1, $this->sentBodies());
        $this->assertSame('manual_reply_sent', $row->fresh()->failure_reason);

        [$business2, $campaign2, , , $row2] = $this->deferredReply2();
        $campaign2->update(['status' => 'paused']);
        $this->travel(10)->seconds();
        $this->runDeferred($row2);
        $this->assertSame('paused', $row2->fresh()->status, 'A paused campaign holds the send; it is not delivered.');
        $this->assertNull($row2->fresh()->sent_at);
    }

    private function deferredReply2(): array
    {
        [, $business2, $workspace2] = $this->agency('Second Agency');
        $this->saveScript($workspace2);
        $c = $this->managedCampaign($workspace2);
        $a = $this->member($workspace2, $c, self::P1);
        $b = $this->member($workspace2, $c, self::P2);
        $this->reply($business2, $a, self::P1);
        $this->reply($business2, $b, self::P2);

        return [$business2, $c, $b, null, $this->outboundRow($b)];
    }

    // ---- visibility and switches ----------------------------------------------------------------------------------------------

    public function test_a_deferred_send_is_visible_in_the_campaign_diagnostics(): void
    {
        [, $campaign, , , $row] = $this->deferredReply();
        $workspace = Workspace::find($campaign->workspace_id);

        $d = app(OutreachCampaignDiagnostics::class)->forCampaign($workspace, $campaign->fresh());

        $this->assertSame(1, $d['deferred'][0]['count']);
        $this->assertSame('rate_limited', $d['deferred'][0]['reason']);
        $this->assertStringContainsString('one text at a time', $d['deferred'][0]['label']);
        $this->assertNotNull($d['deferred'][0]['next_at']);
    }


    public function test_opener_cap_uses_actual_sent_time_even_when_claim_is_days_old(): void
    {
        config(['outreach.send_pacing.opener_daily_cap' => 2]);
        [$workspace, , $campaign] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $campaign, self::P1);
        $m2 = $this->member($workspace, $campaign, self::P2);
        $m3 = $this->member($workspace, $campaign, self::P3);

        $this->opener($m1);
        $this->travel(10)->seconds();
        $this->opener($m2);
        $this->assertCount(2, $this->sentBodies());

        $sent = AgencyProspectMessage::query()
            ->whereIn('campaign_member_id', [$m1->id, $m2->id])
            ->where('purpose', AgencyProspectMessage::PURPOSE_INITIAL)
            ->get();

        // Deferred messages were originally claimed days earlier; a new
        // sender-day cap must still count them when they are delivered.
        foreach ($sent as $row) {
            $row->created_at = now()->subDays(2);
            $row->save();
        }

        $this->travel(10)->seconds();
        $this->opener($m3);
        $third = $this->outboundRow($m3);

        $this->assertSame('opener_daily_cap', $third->failure_reason);
        $this->assertSame('paused', $third->status);
        $this->assertEqualsWithDelta($sent->first()->sent_at->copy()->addDay()->timestamp,
            $third->deferred_until->timestamp, 10);
    }

    public function test_campaign_resume_recovers_a_rate_deferred_reply_after_its_job_ran_while_paused(): void
    {
        [$workspace, $business, $campaign] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $campaign, self::P1);
        $m2 = $this->member($workspace, $campaign, self::P2);
        $this->reply($business, $m1, self::P1);
        $this->reply($business, $m2, self::P2);
        $waiting = $this->outboundRow($m2);

        $campaign->update(['status' => 'paused']);
        $this->travel(20)->seconds();
        $this->runDeferred($waiting);
        $this->assertSame('paused', $waiting->fresh()->status);
        $this->assertCount(1, $this->sentBodies());

        // This regression is about recovery after a user resumes; agency
        // onboarding/readiness itself is covered by the existing readiness suite.
        // The fixture does not provision the full wallet/verification checklist.
        $readiness = \Mockery::mock(\App\Library\AgencyOutreach\AgencyOutreachReadiness::class);
        $readiness->shouldReceive('forWorkspace')
            ->andReturn(new \App\Library\AgencyOutreach\OutreachReadiness([]));
        app()->instance(\App\Library\AgencyOutreach\AgencyOutreachReadiness::class, $readiness);

        Queue::assertPushed(OutreachDeferredSendJob::class, 1);
        $resumed = app(\App\Library\AgencyOutreach\OutreachCampaignService::class)
            ->resume($workspace, $campaign->fresh());
        $this->assertTrue($resumed['ok'], $resumed['error'] ?? 'Campaign should resume.');
        Queue::assertPushed(OutreachDeferredSendJob::class, 2);
        $this->runDeferred($waiting);

        $this->assertSame('sent', $waiting->fresh()->status);
        $this->assertCount(2, $this->sentBodies());
    }

    public function test_a_cancelled_rate_deferred_followup_never_sends_or_blocks_the_new_reply(): void
    {
        [$workspace, $business, $campaign] = $this->agencyWithCampaign();
        $member = $this->member($workspace, $campaign, self::P1);
        $member->update([
            'followup_at' => now()->subMinute(),
            'followup_cancelled_at' => now(),
            'booking_link_sent_at' => now()->subHour(),
        ]);
        $deferred = AgencyProspectMessage::create([
            'workspace_id' => $workspace->id,
            'campaign_member_id' => $member->id,
            'direction' => AgencyProspectMessage::DIRECTION_OUTBOUND,
            'purpose' => AgencyProspectMessage::PURPOSE_FOLLOWUP,
            'operation_key' => 'outreach:followup:' . $member->id,
            'body' => 'Checking in about our call.',
            'status' => AgencyProspectMessage::STATUS_PAUSED,
            'failure_reason' => 'rate_limited',
            'deferred_until' => now()->subSecond(),
            'stage_from' => $member->stage->value,
            'stage_to' => $member->stage->value,
            'sequence_step_id' => 'legacy-followup',
        ]);

        // An ordinary inbound response must not be silenced by the cancelled
        // follow-up's paused row; the old delayed retry must not send a nudge.
        $this->reply($business, $member, self::P1);
        $this->assertSame('failed', $deferred->fresh()->status);
        $this->assertSame('followup_cancelled', $deferred->fresh()->failure_reason);
        $this->assertCount(1, $this->sentBodies());

        $this->runDeferred($deferred);
        $this->assertCount(1, $this->sentBodies());
    }


    public function test_stale_responder_never_cancels_a_newer_rate_deferred_reply(): void
    {
        [$workspace, $business, $campaign] = $this->agencyWithCampaign();
        $occupant = $this->member($workspace, $campaign, self::P1);
        $prospect = $this->member($workspace, $campaign, self::P2);
        $this->reply($business, $occupant, self::P1); // occupies this number for 10 seconds

        $this->inbound($business, 'sounds good', self::P2);
        $old = AgencyProspectMessage::query()->where('campaign_member_id', $prospect->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)->orderByDesc('id')->firstOrFail();

        $this->inbound($business, 'actually how much does it cost?', self::P2);
        $new = AgencyProspectMessage::query()->where('campaign_member_id', $prospect->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)->orderByDesc('id')->firstOrFail();

        app()->call([new OutreachRespondJob($prospect->id, $new->id), 'handle']);
        $newRow = $this->outboundRow($prospect);
        $this->assertSame('paused', $newRow->status);

        app()->call([new OutreachRespondJob($prospect->id, $old->id), 'handle']);
        $this->assertSame('paused', $newRow->fresh()->status, 'Stale work cannot cancel the newer queued reply.');
        $this->assertSame('handled', $old->fresh()->status, 'The older message was answered inside the newer one\'s group.');
        $this->assertNull($old->fresh()->failure_reason);

        $this->travel(10)->seconds();
        $this->runDeferred($newRow);
        $this->assertSame('sent', $newRow->fresh()->status);
        $this->assertCount(2, $this->sentBodies());
    }

    public function test_paused_campaign_does_not_starve_an_active_campaign_opener(): void
    {
        [$workspace, $business, $campaign] = $this->agencyWithCampaign();
        $other = $this->managedCampaign($workspace, ['name' => 'Active opener campaign']);
        $one = $this->member($workspace, $campaign, self::P1);
        $two = $this->member($workspace, $campaign, self::P2);
        $opener = $this->member($workspace, $other, self::P3);

        $this->reply($business, $one, self::P1);
        $this->reply($business, $two, self::P2);
        $this->assertSame('paused', $this->outboundRow($two)->status);
        $campaign->update(['status' => 'paused']);
        $this->travel(10)->seconds();

        $this->opener($opener);
        $this->assertSame('sent', $this->outboundRow($opener)->fresh()->status,
            'An undeliverable held reply from another campaign is not higher-priority work.');
        $this->assertCount(2, $this->sentBodies());
    }


    public function test_customer_inbound_supersedes_rate_deferred_opener_before_retry(): void
    {
        [$workspace, $business, $campaign] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $campaign, self::P1);
        $m2 = $this->member($workspace, $campaign, self::P2);

        $this->opener($m1);  // uses the sender's first slot
        $this->opener($m2);  // its unsent opener is deferred
        $opener = $this->outboundRow($m2);
        $this->assertSame('paused', $opener->status);

        // Their message is more important than a now-stale cold opener.
        $this->inbound($business, 'sounds good', self::P2);
        $inbound = AgencyProspectMessage::query()
            ->where('campaign_member_id', $m2->id)
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)
            ->orderByDesc('id')->firstOrFail();

        app()->call([new OutreachRespondJob($m2->id, $inbound->id), 'handle']);
        $this->assertSame('failed', $opener->fresh()->status);
        $this->assertSame('superseded_by_inbound', $opener->fresh()->failure_reason);

        $this->travel(10)->seconds();
        $this->runDeferred($opener);
        $this->assertSame('failed', $opener->fresh()->status);
        $this->assertNull($opener->fresh()->sent_at);
        $this->assertSame(1, AgencyProspectMessage::query()
            ->where('campaign_member_id', $m2->id)->where('purpose', AgencyProspectMessage::PURPOSE_AI_REPLY)->count(),
            'The real reply was claimed, rather than silenced by the opener.');

        $reply = $this->outboundRow($m2);
        if ($reply->status === AgencyProspectMessage::STATUS_PAUSED) {
            $this->runDeferred($reply);
        }
        $this->assertSame('sent', $reply->fresh()->status);
        $this->assertCount(2, $this->sentBodies(), 'No third, stale cold opener is ever sent.');
    }


    public function test_obsolete_deferred_followup_cannot_cancel_its_new_timed_successor(): void
    {
        [$workspace, , $campaign] = $this->agencyWithCampaign();
        $member = $this->member($workspace, $campaign, self::P1);
        \App\Library\AgencyOutreach\OutreachScriptManager::save($workspace, ['sequence_steps' => [
            ['id' => 'a', 'body' => 'Alpha text.', 'advance_on' => 'reply', 'enabled' => true],
            ['id' => 't1', 'body' => 'Old nudge.', 'advance_on' => 'time', 'delay_hours' => 2, 'enabled' => true],
            ['id' => 'b', 'body' => 'Beta text.', 'advance_on' => 'reply', 'enabled' => true],
            ['id' => 't2', 'body' => 'New nudge.', 'advance_on' => 'time', 'delay_hours' => 3, 'enabled' => true],
        ]]);
        $when = now()->addHours(3);
        $member->update([
            'sequence_sent_ids' => ['a', 'b'],
            'followup_at' => $when,
            'followup_sent_at' => null,
            'followup_cancelled_at' => null,
        ]);
        $old = AgencyProspectMessage::create([
            'workspace_id' => $workspace->id,
            'campaign_member_id' => $member->id,
            'direction' => AgencyProspectMessage::DIRECTION_OUTBOUND,
            'purpose' => AgencyProspectMessage::PURPOSE_FOLLOWUP,
            'operation_key' => 'outreach:followup:' . $member->id . ':t1',
            'body' => 'Old nudge.',
            'status' => AgencyProspectMessage::STATUS_PAUSED,
            'failure_reason' => 'rate_limited',
            'sequence_step_id' => 't1',
            'stage_from' => $member->stage->value,
            'stage_to' => $member->stage->value,
            'deferred_until' => now()->subSecond(),
        ]);

        $this->runDeferred($old);
        $this->assertSame('failed', $old->fresh()->status);
        $this->assertSame('followup_cancelled', $old->fresh()->failure_reason);
        $this->assertNull($member->fresh()->followup_cancelled_at);
        $this->assertEqualsWithDelta($when->timestamp, $member->fresh()->followup_at->timestamp, 1,
            'The newer T2 timer must survive rejection of obsolete T1.');

        $this->travel(3)->hours();
        app()->call([new \App\Jobs\Outreach\OutreachFollowUpJob($member->id), 'handle']);
        $this->assertSame(['New nudge.'], $this->sentBodies());
        $this->assertContains('t2', $member->fresh()->sequence_sent_ids);
    }

    public function test_pacing_is_off_on_a_synchronous_queue_so_nothing_is_stuck(): void
    {
        config(['queue.default' => 'sync']);

        $this->assertFalse(OutreachSendBudget::enabled());
    }

    // ---- the Agency's adjustable opener limit ---------------------------------------------------------------------------------

    private function setCap(Workspace $workspace, ?int $cap): void
    {
        \App\Models\AgencyProspectingSetting::query()->where('workspace_id', $workspace->id)->update(['opener_daily_cap' => $cap]);
    }

    /** @param list<AgencyProspectCampaignMember> $members */
    private function sendOpeners(array $members): void
    {
        foreach ($members as $m) {
            $this->opener($m);
            $this->travel(10)->seconds();
        }
    }

    public function test_an_agency_without_a_saved_limit_defaults_to_fifty(): void
    {
        [$workspace, , $c1] = $this->agencyWithCampaign();
        $this->saveScript($workspace);
        $this->assertNull(\App\Models\AgencyProspectingSetting::where('workspace_id', $workspace->id)->value('opener_daily_cap'));

        $members = [];
        foreach (range(1, 51) as $i) {
            $members[] = $this->member($workspace, $c1, '1202556' . str_pad((string) $i, 4, '0', STR_PAD_LEFT));
        }
        $this->sendOpeners($members);

        $this->assertCount(50, $this->sentBodies(), 'Exactly 50 openers fit by default.');
        $this->assertSame('opener_daily_cap', $this->outboundRow($members[50])->failure_reason);
    }

    public function test_a_saved_limit_of_25_and_of_100_is_used_with_an_exact_boundary(): void
    {
        [$workspace, , $c1] = $this->agencyWithCampaign();
        $this->setCap($workspace, 25);

        $members = [];
        foreach (range(1, 26) as $i) {
            $members[] = $this->member($workspace, $c1, '1202557' . str_pad((string) $i, 4, '0', STR_PAD_LEFT));
        }
        $this->sendOpeners($members);
        $this->assertCount(25, $this->sentBodies(), 'The 25th is sent, the 26th waits.');
        $this->assertSame('paused', $this->outboundRow($members[25])->status);

        // Raised to 100 (no restart, no resend): the waiting opener goes out on its deferred retry, once.
        $this->setCap($workspace, 100);
        $row = $this->outboundRow($members[25]);
        $this->travel(10)->seconds();
        $this->runDeferred($row);
        $this->runDeferred($row->fresh());                                               // a duplicate run
        $this->assertCount(26, $this->sentBodies(), 'Sent exactly once, no duplicates, nothing else resent.');
        $this->assertSame('sent', $row->fresh()->status);
    }

    public function test_lowering_the_limit_applies_to_the_next_check_and_the_cap_is_shared_by_campaigns(): void
    {
        [$workspace, , $c1] = $this->agencyWithCampaign();
        $c2 = $this->managedCampaign($workspace, ['name' => 'Second']);
        $this->setCap($workspace, 2);

        $a = $this->member($workspace, $c1, self::P1);
        $b = $this->member($workspace, $c2, self::P2);
        $c = $this->member($workspace, $c2, self::P3);
        $this->sendOpeners([$a, $b, $c]);

        $this->assertCount(2, $this->sentBodies(), 'Two campaigns, one shared cap on the number.');
        $this->assertSame('opener_daily_cap', $this->outboundRow($c)->failure_reason);
    }

    public function test_the_saved_limit_never_blocks_replies(): void
    {
        [$workspace, $business, $c1] = $this->agencyWithCampaign();
        $this->setCap($workspace, 1);
        $first = $this->member($workspace, $c1, self::P1);
        $existing = $this->member($workspace, $c1, self::P2);

        $this->sendOpeners([$first]);
        $this->reply($business, $existing, self::P2);

        $this->assertCount(2, $this->sentBodies());
    }

    public function test_another_workspaces_limit_does_not_apply(): void
    {
        [$workspace, , $c1] = $this->agencyWithCampaign();
        [$other] = $this->agencyWithCampaign();
        $this->setCap($other, 1);

        $members = [$this->member($workspace, $c1, self::P1), $this->member($workspace, $c1, self::P2)];
        $this->sendOpeners($members);

        $this->assertCount(2, $this->sentBodies(), 'The other Agency\'s limit of 1 does not touch this one.');
    }

    // ---- slot-lock contention before dispatch ------------------------------------------------------------------

    /**
     * Makes the next $times "lock the send slot" SELECT ... FOR UPDATE fail exactly as MySQL reports a
     * deadlock (1213 / SQLSTATE 40001). `hit` proves the failure really happened.
     */
    private function deadlockTheSlotLock(int $times): \stdClass
    {
        $state = (object) ['left' => $times, 'hit' => 0];

        DB::listen(function (QueryExecuted $query) use ($state): void {
            if ($state->left > 0 && str_contains($query->sql, 'outreach_send_slots') && str_contains($query->sql, 'for update')) {
                $state->left--;
                $state->hit++;
                $pdo = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001);
                $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

                throw new QueryException($query->connectionName, $query->sql, $query->bindings, $pdo);
            }
        });

        return $state;
    }

    /** @return array{0: AgencyProspectCampaignMember, 1: AgencyProspectMessage, 2: Workspace, 3: AgencyProspectCampaign, 4: Business} an opener deferred behind the first one */
    private function deferredOpener(): array
    {
        config(['outreach.send_pacing.reservation_backoff_ms' => 0]);   // no real pause in tests
        [$workspace, $business, $campaign] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $campaign, self::P1);
        $m2 = $this->member($workspace, $campaign, self::P2);
        $this->opener($m1);
        $this->opener($m2);
        $row = $this->outboundRow($m2);
        $this->assertSame('paused', $row->status);
        $this->assertSame('rate_limited', $row->failure_reason);
        $this->assertCount(1, $this->sentBodies());

        return [$m2, $row, $workspace, $campaign, $business];
    }

    public function test_a_deadlock_on_the_slot_lock_is_retried_and_the_deferred_opener_sends_exactly_once(): void
    {
        [, $row] = $this->deferredOpener();
        $key = $row->operation_key;

        $this->travel(10)->seconds();
        $deadlocks = $this->deadlockTheSlotLock(2);                                      // fewer than the three attempts
        $this->runDeferred($row);

        $this->assertSame(2, $deadlocks->hit, 'The deadlock really happened twice.');
        $this->assertSame('sent', $row->fresh()->status);
        $this->assertNull($row->fresh()->failure_reason);
        $this->assertSame($key, $row->fresh()->operation_key, 'The same message and operation key.');
        $this->assertCount(2, $this->sentBodies());

        $this->runDeferred($row->fresh());                                               // duplicate deliveries
        $this->runDeferred($row->fresh());
        $this->assertCount(2, $this->sentBodies(), 'Dispatched once.');
        $this->assertSame(1, AgencyProspectMessage::where('operation_key', $key)->count());
        $this->assertSame(1, DB::table('business_messaging_operations')->where('operation_key', $key)->count());
    }

    public function test_exhausted_slot_lock_retries_leave_a_scheduled_deferral_and_make_no_provider_call(): void
    {
        [, $row, $workspace, $campaign] = $this->deferredOpener();
        $key = $row->operation_key;
        $jobsBefore = Queue::pushed(OutreachDeferredSendJob::class)->count();

        $this->travel(10)->seconds();
        $deadlocks = $this->deadlockTheSlotLock(99);                                     // never clears
        $this->runDeferred($row);

        $this->assertSame(3, $deadlocks->hit, 'Bounded: exactly the configured three attempts.');
        $fresh = $row->fresh();
        $this->assertSame('paused', $fresh->status, 'Not left pending.');
        $this->assertSame('rate_limited', $fresh->failure_reason);
        $this->assertNull($fresh->sent_at);
        $this->assertGreaterThan(now()->timestamp, $fresh->deferred_until->timestamp, 'A future retry time is recorded.');
        $this->assertSame($jobsBefore + 1, Queue::pushed(OutreachDeferredSendJob::class)->count(), 'A new delayed job is scheduled.');
        Queue::assertPushed(OutreachDeferredSendJob::class, fn ($job) => $job->delay !== null);
        $this->assertCount(1, $this->sentBodies(), 'Zero provider calls for this message.');
        $this->assertSame(0, DB::table('business_messaging_operations')->where('operation_key', $key)->count(), 'No dispatch was attempted.');

        $d = app(OutreachCampaignDiagnostics::class)->forCampaign($workspace, $campaign->fresh());
        $this->assertSame(1, $d['deferred'][0]['count'], 'The outcome is visible in the campaign diagnostics.');

        // Recovery: contention clears, the delayed job runs, and it sends once under the same key.
        $deadlocks->left = 0;
        $this->travel(40)->seconds();
        $this->runDeferred($fresh);
        $this->runDeferred($fresh->fresh());                                             // a duplicate delivery
        $this->assertSame('sent', $row->fresh()->status);
        $this->assertCount(2, $this->sentBodies());
        $this->assertSame(1, AgencyProspectMessage::where('operation_key', $key)->count());
    }

    public function test_an_opt_out_while_the_send_is_deferred_by_contention_prevents_the_retry(): void
    {
        [$m2, $row, , , $business] = $this->deferredOpener();

        $this->travel(10)->seconds();
        $this->deadlockTheSlotLock(99);
        $this->runDeferred($row);
        $this->assertSame('paused', $row->fresh()->status);

        $this->inbound($business, 'STOP', self::P2);
        $this->travel(40)->seconds();
        $this->runDeferred($row->fresh());

        $this->assertSame('failed', $row->fresh()->status, 'Eligibility is re-checked when the work resumes.');
        $this->assertCount(1, $this->sentBodies());
        $this->assertSame(99, $m2->fresh()->stage->value);
    }

    public function test_a_reply_deferred_by_contention_keeps_its_sender_slot_so_an_opener_cannot_overtake_it(): void
    {
        config(['outreach.send_pacing.reservation_backoff_ms' => 0]);
        [$workspace, $business, $campaign] = $this->agencyWithCampaign();
        $m1 = $this->member($workspace, $campaign, self::P1);
        $m2 = $this->member($workspace, $campaign, self::P2);
        $m3 = $this->member($workspace, $campaign, self::P3);
        $this->reply($business, $m1, self::P1);                                          // sends, so the slot exists
        $this->assertCount(1, $this->sentBodies());

        $this->travel(10)->seconds();                                                    // the budget is free again
        $deadlocks = $this->deadlockTheSlotLock(99);
        $this->reply($business, $m2, self::P2);                                          // a NEW reply row: contention exhausts

        $this->assertSame(3, $deadlocks->hit);
        $reply = $this->outboundRow($m2);
        $this->assertSame('paused', $reply->status);
        $this->assertSame('rate_limited', $reply->failure_reason);
        $this->assertNotNull($reply->outreach_send_slot_id, 'The sender slot association survives the rolled-back reservation.');
        $this->assertCount(1, $this->sentBodies());

        $deadlocks->left = 0;                                                            // contention clears
        $this->opener($m3);                                                              // a cold opener tries to go first

        $this->assertSame('paused', $this->outboundRow($m3)->status, 'The opener waits behind the deferred reply.');
        $this->assertCount(1, $this->sentBodies(), 'No opener overtook the waiting reply.');
    }

    public function test_only_lock_contention_is_retried(): void
    {
        $this->assertFalse(\App\Library\AgencyOutreach\OutreachSendBudget::isLockContention(new \RuntimeException('Duplicate entry for key')));
        $this->assertTrue(\App\Library\AgencyOutreach\OutreachSendBudget::isLockContention(new \RuntimeException('x', 0, new \Exception('Lock wait timeout exceeded; try restarting transaction'))));
    }
}
