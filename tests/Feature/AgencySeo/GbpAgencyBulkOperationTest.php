<?php

namespace Tests\Feature\AgencySeo;

use App\Library\Assistant\Agency\AgencyAssistant;
use App\Models\AgencySeoTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** The all-client Google operations inside the shared agency assistant; runs only where that engine is installed. */
class GbpAgencyBulkOperationTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use GbpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(AgencyAssistant::class)) {
            $this->markTestSkipped('The shared assistant engine is not installed.');
        }
        $this->setUpGbp();
        config(['grove.api_enabled' => true, 'gbp_autopilot.ai_actions.enabled' => true, 'grove.enabled_modules' => ['*']]);
    }

    protected function tearDown(): void
    {
        if (class_exists(AgencyAssistant::class)) {
            $this->tearDownGbp();
        }
        parent::tearDown();
    }

    public function test_an_all_client_month_is_previewed_approved_once_and_only_queues(): void
    {
        $this->setReviews();
        $agency = $this->ctx['agencyWorkspace']->fresh();
        $owner = $this->ctx['agencyOwner']->user;
        $assistant = app(AgencyAssistant::class);
        $before = AgencySeoTask::query()->count();

        $proposal = $assistant->prepare($agency, $owner, 'agency_google_month', [], (string) Str::uuid());
        $this->assertSame($before, AgencySeoTask::query()->count(), 'A preview writes no task.');
        $this->assertSame([$this->ctx['clientBusiness']->uid], array_column($proposal->preview['clients'], 'client'));

        $done = $assistant->confirm($agency, $owner, $proposal->uid, $assistant->token($proposal));

        $this->assertSame('completed', $done->status);
        $this->assertGreaterThan($before, AgencySeoTask::query()->count());
        $this->assertSame([], $this->publishing->writes());
        $assistant->confirm($agency, $owner, $proposal->uid, $assistant->token($proposal));
        $this->assertCount(1, $done->fresh()->results, 'Confirming twice does nothing more.');
    }

    public function test_a_declined_proposal_prepares_nothing(): void
    {
        $agency = $this->ctx['agencyWorkspace']->fresh();
        $owner = $this->ctx['agencyOwner']->user;
        $assistant = app(AgencyAssistant::class);
        $before = AgencySeoTask::query()->count();
        $proposal = $assistant->prepare($agency, $owner, 'agency_google_month', [], (string) Str::uuid());

        $assistant->cancel($agency, $owner, $proposal->uid);
        $assistant->confirm($agency, $owner, $proposal->uid, $assistant->token($proposal));

        $this->assertSame($before, AgencySeoTask::query()->count());
    }

    public function test_a_client_unlinked_after_the_preview_is_skipped_and_a_wrong_confirmation_is_refused(): void
    {
        $this->setReviews();
        $agency = $this->ctx['agencyWorkspace']->fresh();
        $owner = $this->ctx['agencyOwner']->user;
        $assistant = app(AgencyAssistant::class);
        $before = AgencySeoTask::query()->count();
        $proposal = $assistant->prepare($agency, $owner, 'agency_google_month', [], (string) Str::uuid());

        try {
            $assistant->confirm($agency, $owner, $proposal->uid, 'not-the-token');
            $this->fail('A wrong confirmation was accepted.');
        } catch (\App\Library\Assistant\AssistantActionRefused $e) {
            $this->assertSame($before, AgencySeoTask::query()->count());
        }

        app(\App\Library\Workspace\AgencyClientRelationshipManager::class)->terminate((int) $owner->id, $this->ctx['relationship']->fresh(), 'Ended.');
        $done = $assistant->confirm($agency, $owner, $proposal->uid, $assistant->token($proposal));

        $this->assertSame('failed', $done->status);
        $this->assertSame(['skipped'], array_column($done->results, 'status'));
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_switching_google_actions_off_after_the_preview_stops_the_run(): void
    {
        $agency = $this->ctx['agencyWorkspace']->fresh();
        $owner = $this->ctx['agencyOwner']->user;
        $assistant = app(AgencyAssistant::class);
        $proposal = $assistant->prepare($agency, $owner, 'agency_google_month', [], (string) Str::uuid());
        $before = AgencySeoTask::query()->count();

        config(['gbp_autopilot.ai_actions.enabled' => false]);
        $done = $assistant->confirm($agency, $owner, $proposal->uid, $assistant->token($proposal));

        $this->assertSame(['skipped'], array_column($done->results, 'status'));
        $this->assertSame($before, AgencySeoTask::query()->count());
    }

    /** Business Intelligence shows the replies this module drafted, with its complaint flags, and publishes nothing. */
    public function test_the_insight_review_tool_sees_the_drafts_and_their_flags(): void
    {
        if (! class_exists(\App\Library\Insights\Assistant\PrepareReviewRepliesTool::class)) {
            $this->markTestSkipped('Business Intelligence is not installed.');
        }
        config(['business_insights.enabled' => true]);
        $business = $this->ctx['clientBusiness']->fresh();
        app(\App\Library\GbpPublishing\GbpPublishDrafter::class)->draftReplies($business, $this->binding(), [
            $this->review('a', 5, 'Lovely booth and friendly team.'), $this->review('b', 2, 'They never showed up and I want a refund.')]);
        $this->binding()->update(['business_location_id' => $business->locations()->first()->id]);
        $user = $this->ctx['clientOwner']->user;
        $this->authenticateAs($this->ctx['clientOwner']);
        $shell = app(\App\Library\Navigation\CustomerShellComposer::class);
        $customer = $shell->currentContext($user);
        $context = new \App\Library\Assistant\AssistantContext($this->ctx['clientWorkspace']->fresh(), $business, $user, $customer,
            $shell->currentMenuEntitlements($customer), [], [$this->ctx['clientWorkspace']->uid, $business->uid]);

        $preview = app(\App\Library\Insights\Assistant\PrepareReviewRepliesTool::class)->prepare($context, []);
        $text = json_encode($preview);

        $this->assertStringContainsString('Needs your attention', (string) $text);
        $this->assertStringContainsString('low rating', (string) $text);
        $this->assertSame([], $this->publishing->writes());
    }
}
