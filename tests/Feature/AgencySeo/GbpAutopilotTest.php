<?php

namespace Tests\Feature\AgencySeo;

use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\TaskRunner;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\MediaRights;
use App\Library\GbpAutopilot\PostGuard;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoTask;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpPublishItem;
use App\Models\Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Modes, standing authorizations, posts, reviews and photos (docs/seo/GBP-AUTOPILOT.md). */
class GbpAutopilotTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use GbpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGbp();
    }

    protected function tearDown(): void
    {
        $this->tearDownGbp();
        parent::tearDown();
    }

    /** @return \Illuminate\Support\Collection<int, AgencySeoTask> */
    private function replies(): \Illuminate\Support\Collection
    {
        return AgencySeoTask::query()->where('rule_id', 'REV-REPLY')->orderBy('id')->get()
            ->keyBy(fn (AgencySeoTask $t) => (int) GbpPublishItem::query()->where('uid', $t->subject)->value('review_rating'));
    }

    public function test_the_default_is_assisted_and_nothing_reaches_google_without_an_approval(): void
    {
        $this->assertSame(GbpSettings::ASSISTED, GbpSettings::mode((int) $this->ctx['agencyWorkspace']->id, (int) $this->ctx['clientBusiness']->id));
        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you'));
        $this->photo();

        $this->refresh();
        $this->publish();

        $this->assertNotEmpty($this->replies());
        $this->assertSame([], $this->publishing->writes());
        $this->assertSame([], $this->profile->writes);
    }

    public function test_manual_mode_only_recommends_and_refuses_approval(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth'));
        $this->refresh();
        $task = $this->replies()[5];
        $this->mode(GbpSettings::MANUAL);

        try {
            $this->approve($task);
            $this->fail('Manual mode must refuse.');
        } catch (ExecutionRefused $e) {
            $this->assertStringContainsString('Manual mode', $e->getMessage());
        }
        $this->refresh();
        $this->assertSame(TaskStatus::Blocked, $task->fresh()->status);
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_autopilot_mode_alone_does_nothing_and_only_the_owner_can_authorize_it(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth'));
        $this->mode(GbpSettings::AUTOPILOT);
        $this->refresh();
        $this->assertSame(TaskStatus::AwaitingApproval, $this->replies()[5]->status);

        $staff = $this->createAgencyManagedClient(clientBusinessName: 'Other Co', clientWorkspaceName: 'Other');
        try {
            app(Authorizations::class)->grant($staff['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness'], 'review_reply', 5, 'Agreed by email.');
            $this->fail('Another agency must not authorize.');
        } catch (ExecutionRefused) {
        }
        try {
            app(Authorizations::class)->grant($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness'], 'review_reply', 5, 'ok');
            $this->fail('Consent must be recorded.');
        } catch (ExecutionRefused) {
        }
        $this->assertSame(0, GbpAutopilotAuthorization::query()->count());
    }

    public function test_autopilot_replies_only_to_routine_positive_reviews(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you'), $this->review('R2', 2, 'They were late and rude'),
            $this->review('R3', 4, 'Great but I want a refund for the deposit'));
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('review_reply', 4);

        $this->refresh();

        $replies = $this->replies();
        $this->assertNotSame(TaskStatus::AwaitingApproval, $replies[5]->status);
        $this->assertSame(TaskStatus::AwaitingApproval, $replies[2]->status);
        $this->assertSame(TaskStatus::AwaitingApproval, $replies[4]->status, 'A refund is a person\'s call.');
        $this->assertSame('high', $replies[2]->priority);

        $this->publish();
        $this->assertCount(1, $this->publishing->writes());
        $this->assertSame('replyToReview', $this->publishing->writes()[0]['call']);
    }

    public function test_the_server_switch_and_a_pause_both_hold_autopilot(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you'));
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('review_reply', 5);
        config(['gbp_autopilot.autopilot.enabled' => false]);
        $this->refresh();
        $this->assertSame(TaskStatus::AwaitingApproval, $this->replies()[5]->status);

        config(['gbp_autopilot.autopilot.enabled' => true]);
        $this->refresh();
        $this->context()->clientSettings((int) $this->ctx['agencyWorkspace']->id, (int) $this->ctx['clientBusiness']->id)->fill(['paused_at' => now()])->save();
        $this->publish();
        $this->assertSame([], $this->publishing->writes(), 'Paused: the approved reply waits.');
    }

    public function test_revoking_pulls_back_what_autopilot_approved_and_has_not_sent(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you'));
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('review_reply', 5);
        $this->refresh();
        $item = GbpPublishItem::query()->where('kind', 'review_reply')->firstOrFail();
        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $item->status);

        app(Authorizations::class)->revoke($this->ctx['clientOwner']->user, $this->ctx['agencyWorkspace'], $this->ctx['clientBusiness'], null, 'Stopped by the business.');

        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $item->fresh()->status);
        $this->assertSame(TaskStatus::AwaitingApproval, $this->replies()[5]->status);
        $this->publish();
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_an_autopilot_reply_is_not_sent_over_a_review_answered_on_google_or_no_longer_visible(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you'));
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('review_reply', 5);
        $this->refresh();
        $item = GbpPublishItem::query()->where('kind', 'review_reply')->firstOrFail();

        $this->setReviews();
        $this->publish();
        $this->assertSame('review_not_seen', $item->fresh()->failure_reason);
        $this->assertSame([], $this->publishing->writes());

        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you', true));
        $this->publish();
        $this->assertSame(GbpPublishItem::STATUS_REJECTED, $item->fresh()->status);
        $this->assertSame('already_replied', $item->fresh()->failure_reason);
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_a_reply_google_rejects_in_moderation_is_recorded_as_not_published(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you'));
        $this->refresh();
        $this->approve($this->replies()[5]);
        $this->publish();
        $item = GbpPublishItem::query()->where('kind', 'review_reply')->firstOrFail();
        $this->assertSame(GbpPublishItem::STATUS_PUBLISHED, $item->status);

        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you', true, 'REJECTED'));
        app(\App\Library\GbpPublishing\GbpPublishDrafter::class)->draftReplies($this->ctx['clientBusiness']->fresh(), $this->binding(),
            app(\App\Library\GbpPublishing\GbpPublisher::class)->recentReviews($this->binding()));

        $this->assertSame(GbpPublishItem::STATUS_FAILED, $item->fresh()->status);
        $this->assertSame('reply_rejected', $item->fresh()->failure_reason);
        $this->assertTrue(Notifications::query()->where('message', 'like', '%did not show a review reply%')->exists());
    }

    public function test_a_reply_repeating_the_reviewers_contact_details_is_never_sent(): void
    {
        $item = $this->item(['kind' => 'review_reply', 'source' => 'review', 'review_resource_name' => self::LOCATION.'/reviews/R1',
            'review_rating' => 5, 'review_excerpt' => 'Call me on 416-555-9999', 'body' => 'We will call 416-555-9999.',
            'status' => GbpPublishItem::STATUS_APPROVED, 'approved_at' => now()]);

        $this->publish();

        $this->assertSame('reveals_private_data', $item->fresh()->failure_reason);
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_planned_posts_carry_no_phone_number_and_do_not_repeat(): void
    {
        $this->refresh();
        $posts = AgencySeoContent::query()->where('type', 'gbp_post')->pluck('body')->all();

        $this->assertNotEmpty($posts);
        foreach ($posts as $i => $body) {
            $this->assertSame([], PostGuard::problems($body), $body);
            $this->assertFalse(PostGuard::repeats($body, array_slice($posts, $i + 1)), $body);
        }
    }

    public function test_autopilot_posts_within_the_weekly_limit_with_a_tracked_link(): void
    {
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('post', 1);
        $asset = $this->photo();
        $this->refresh();
        $unapproved = AgencySeoTask::query()->where('action_type', 'content')->whereNotNull('payload->autopilot')->count();
        $this->assertSame(0, $unapproved, 'No photo has recorded rights yet, so nothing runs on its own.');

        app(MediaRights::class)->decide($this->ctx['agencyOwner']->user, $this->ctx['clientBusiness'], (int) $asset->id, 'approved', 'ADDITIONAL');
        $this->refresh();
        $this->refresh();

        $approved = AgencySeoTask::query()->where('action_type', 'content')->whereNotNull('payload->autopilot')->get();
        $this->assertCount(1, $approved);

        \Illuminate\Support\Carbon::setTestNow($approved[0]->scheduled_for->copy()->addMinute());
        app(TaskRunner::class)->sweep();
        $this->publish();

        $writes = $this->publishing->writes();
        $this->assertCount(1, $writes);
        $this->assertSame('createPost', $writes[0]['call']);
        $this->assertStringContainsString('utm_source=google', (string) $writes[0]['payload']['ctaUrl']);
    }

    public function test_excluded_photos_are_never_drafted_and_the_same_picture_is_not_uploaded_twice(): void
    {
        $business = $this->ctx['clientBusiness'];
        $excluded = $this->photo('Do not use', 'picture-excluded');
        app(MediaRights::class)->decide($this->ctx['agencyOwner']->user, $business, (int) $excluded->id, 'excluded', 'ADDITIONAL');
        $first = $this->photo('Booth', 'same-bytes');
        $second = $this->photo('Booth again', 'same-bytes');
        app(\App\Library\GbpPublishing\GbpPublishDrafter::class)->draftFromWebsite($business->fresh(), $this->binding());
        $this->assertFalse(GbpPublishItem::query()->where('website_asset_id', $excluded->id)->exists());

        GbpPublishItem::query()->delete();
        foreach ([$first, $second] as $asset) {
            $this->item(['kind' => 'photo', 'body' => null, 'website_asset_id' => $asset->id, 'media_category' => 'INTERIOR',
                'status' => GbpPublishItem::STATUS_APPROVED, 'approved_at' => now()]);
        }
        $this->publish();

        $this->assertCount(1, $this->publishing->writes());
        $this->assertSame('INTERIOR', $this->publishing->writes()[0]['payload']['category']);
        $this->assertSame('duplicate_photo', GbpPublishItem::query()->where('website_asset_id', $second->id)->value('failure_reason'));
    }

    private function context(): \App\Library\AgencySeo\AgencySeoContext
    {
        return app(\App\Library\AgencySeo\AgencySeoContext::class);
    }
}
