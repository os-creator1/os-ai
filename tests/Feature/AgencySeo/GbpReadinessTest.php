<?php

namespace Tests\Feature\AgencySeo;

use App\Library\AgencySeo\ExecutionRefused;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\AutopilotRunner;
use App\Library\GbpAutopilot\Blockers;
use App\Library\GbpAutopilot\CalendarPreview;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\Readiness;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoTask;
use App\Models\GbpPublishItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

class GbpReadinessTest extends TestCase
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

    private function agency(): \App\Models\Workspace
    {
        return $this->ctx['agencyWorkspace']->fresh();
    }

    private function client(): \App\Models\Business
    {
        return $this->ctx['clientBusiness']->fresh();
    }

    public function test_an_agency_that_does_not_own_the_google_project_gets_assisted_not_autopilot(): void
    {
        $this->photo();
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('post', 1);
        config(['gbp_autopilot.autopilot.workspaces' => []]);

        $this->assertNull(app(Authorizations::class)->active($this->agency(), $this->client(), 'post'));
        $this->assertSame(0, app(AutopilotRunner::class)->run($this->agency(), $this->client()));
        $this->assertContains('autopilot_unavailable', array_column(app(Blockers::class)->for($this->agency(), $this->client()), 'key'));
        $this->expectException(ExecutionRefused::class);
        $this->authorizeAutopilot('photo', 1);
    }

    public function test_the_checklist_says_what_is_missing_and_what_happens_next(): void
    {
        $list = app(Readiness::class)->for($this->agency(), $this->client());
        $steps = array_column($list['steps'], 'ok', 'label');

        $this->assertTrue($steps['Google account connected']);
        $this->assertTrue($steps['Profile verified']);
        $this->assertFalse($steps['Approved media']);
        $this->assertFalse($list['automatic']);
        $this->assertNotSame('', $list['next']);
    }

    public function test_the_preview_shows_thirty_days_and_saves_and_sends_nothing(): void
    {
        $this->client()->forceFill(['website_url' => 'https://booth.example'])->save();
        $photo = $this->photo();
        config(['google_business_profile.publishing.enabled' => false]);
        $before = [AgencySeoContent::query()->count(), AgencySeoTask::query()->count(), GbpPublishItem::query()->count()];

        $preview = app(CalendarPreview::class)->build($this->agency(), $this->client());

        $this->assertGreaterThanOrEqual(4, count($preview['posts']));
        $this->assertSame($photo->url(), $preview['posts'][0]['photo']);
        $this->assertStringContainsString('utm_campaign=gbp_post', (string) $preview['posts'][0]['url']);
        $this->assertNotEmpty($preview['costs']);
        $this->assertSame($before, [AgencySeoContent::query()->count(), AgencySeoTask::query()->count(), GbpPublishItem::query()->count()]);
        $this->assertSame([], $this->publishing->writes());
        $this->assertSame([], $this->profile->writes);
    }

    public function test_the_preview_and_client_screens_render(): void
    {
        $this->refresh();
        $this->authenticateAs($this->ctx['agencyOwner']);
        $route = fn (string $name): string => route('customer.workspaces.agency.seo.gbp.'.$name, [$this->agency()->uid, $this->client()->uid]);

        $this->get($route('client'))->assertOk()->assertSee('Setup and readiness')->assertSee('Preview the next 30 days');
        $this->get($route('preview'))->assertOk()->assertSee('Nothing on this page is saved')->assertSee('Expected provider costs');
        $this->get($route('preview').'?reviews=1')->assertOk();
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_nothing_is_promised_that_would_not_happen(): void
    {
        $this->item(['status' => GbpPublishItem::STATUS_APPROVED, 'approved_at' => now(), 'approved_by_user_id' => $this->ctx['agencyOwner']->user_id]);
        config(['google_business_profile.publishing.enabled' => false]);
        $this->assertSame('Nothing: publishing is switched off on this server.', app(Readiness::class)->for($this->agency(), $this->client())['next']);

        config(['google_business_profile.publishing.enabled' => true]);
        $this->mode(GbpSettings::MANUAL);
        $this->assertStringContainsString('Manual mode sends nothing', app(Readiness::class)->for($this->agency(), $this->client())['next']);
    }

    public function test_review_text_expires_while_publishing_is_off(): void
    {
        config(['google_business_profile.publishing.enabled' => false]);
        $item = $this->item(['review_excerpt' => 'Old words', 'review_text_expires_at' => now()->subDay()]);

        $this->artisan('agency-seo:run purge')->assertSuccessful();

        $this->assertNull($item->fresh()->review_excerpt);
    }

    public function test_a_board_approval_is_held_in_manual_mode_and_a_snoozed_request_survives_the_purge(): void
    {
        $item = $this->item(['status' => GbpPublishItem::STATUS_APPROVED, 'approved_at' => now(), 'approved_by_user_id' => $this->ctx['agencyOwner']->user_id]);
        $context = app(\App\Library\AgencySeo\AgencySeoContext::class);
        $this->assertTrue($context->maySend($item, $this->client()));
        $this->mode(GbpSettings::MANUAL);
        $this->assertFalse($context->maySend($item, $this->client()));

        $request = AgencySeoTask::query()->create(['agency_workspace_id' => $this->agency()->id, 'business_id' => $this->client()->id,
            'relationship_id' => $this->ctx['relationship']->id, 'rule_id' => \App\Library\GbpAutopilot\ChangeRequests::RULE, 'subject' => 'request:hours',
            'category' => 'profile', 'action_type' => 'gbp_profile', 'priority' => 'medium', 'status' => \App\Library\AgencySeo\TaskStatus::Snoozed,
            'title' => 'Hours', 'reason' => 'Asked.', 'payload' => ['value' => 'x'], 'proposed_value' => ['v' => 'x'], 'input_hash' => 'h']);
        \Illuminate\Support\Facades\DB::table('agency_seo_tasks')->where('id', $request->id)->update(['created_at' => now()->subDays(90)]);

        app(\App\Library\GbpAutopilot\ProfileHistory::class)->purge();

        $this->assertSame(['v' => 'x'], $request->fresh()->proposed_value);
    }

    public function test_google_values_age_from_when_they_were_read_not_when_the_task_began(): void
    {
        $task = fn (string $subject, int $readDaysAgo) => AgencySeoTask::query()->create(['agency_workspace_id' => $this->agency()->id, 'business_id' => $this->client()->id,
            'relationship_id' => $this->ctx['relationship']->id, 'rule_id' => 'GBP-DUPLICATE', 'subject' => $subject, 'category' => 'profile',
            'action_type' => 'manual', 'priority' => 'medium', 'status' => \App\Library\AgencySeo\TaskStatus::AwaitingApproval, 'title' => 'T', 'reason' => 'R',
            'payload' => [], 'current_value' => ['v' => 'Listing', 'at' => now()->subDays($readDaysAgo)->timestamp], 'input_hash' => $subject]);
        $fresh = $task('a', 1);
        $stale = $task('b', 25);
        \Illuminate\Support\Facades\DB::table('agency_seo_tasks')->whereIn('id', [$fresh->id, $stale->id])->update(['created_at' => now()->subDays(60), 'updated_at' => now()]);

        app(\App\Library\GbpAutopilot\ProfileHistory::class)->purge();

        $this->assertSame('Listing', $fresh->fresh()->current_value['v']);
        $this->assertNull($stale->fresh()->current_value);
    }
}
