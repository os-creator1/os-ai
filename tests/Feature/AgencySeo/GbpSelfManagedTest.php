<?php

namespace Tests\Feature\AgencySeo;

use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Library\AgencySeo\ReportPdf;
use App\Library\GbpAutopilot\Performance;
use App\Library\GbpAutopilot\SelfManaged;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoTask;
use App\Models\GbpAutomationSetting;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpPublishItem;
use App\Models\Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** A business running its own Google automation, plus the added profile operations, blockers and report figures. */
class GbpSelfManagedTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use GbpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGbp();
        // The agency lets the client go: it is now an independent business with the module on its plan.
        AgencyClientWorkspaceRelationship::query()->update(['status' => AgencyClientRelationshipStatus::Terminated->value]);
        $this->authenticateAs($this->ctx['clientOwner']);
    }

    protected function tearDown(): void
    {
        $this->tearDownGbp();
        parent::tearDown();
    }

    public function test_turning_it_on_prepares_drafts_that_wait_for_the_owner_and_only_then_publish(): void
    {
        $this->setReviews($this->review('r1', 5, 'Great night'));
        $this->get($this->at('show'))->assertOk()->assertSee('Turn it on');
        $this->post($this->at('settings'), ['mode' => 'assisted', 'tone' => 'friendly', 'posts_per_week' => 1, 'post_weekday' => 2])->assertRedirect()->assertSessionHas('status', 'success');

        $this->assertNotEmpty(GbpPublishItem::query()->where('business_id', $this->business()->id)->get());
        $this->assertSame([], $this->publishing->writes());
        $task = AgencySeoTask::query()->where('agency_workspace_id', $this->business()->workspace_id)->where('status', 'awaiting_approval')
            ->where('action_type', 'gbp_item')->firstOrFail();
        $this->get($this->at('show'))->assertOk()->assertSee('Waiting for your approval');

        $this->post($this->at('approve', [$task->uid]), ['token' => $task->token()])->assertRedirect()->assertSessionHas('status', 'success');
        $item = GbpPublishItem::query()->where('business_id', $this->business()->id)->where('kind', 'review_reply')->firstOrFail();
        $this->assertContains($item->status, ['approved', 'published']);
        $this->assertSame((int) $this->ctx['clientOwner']->user_id, (int) $item->approved_by_user_id);
    }

    public function test_sensitive_category_changes_need_a_confirmation_and_an_approval_then_verify(): void
    {
        $this->enrol();
        $this->profile->profile['categories'] = ['primaryCategory' => ['name' => 'categories/gcid:photo_booth', 'displayName' => 'Photo booth'], 'additionalCategories' => []];
        app(\App\Library\AgencySeo\Gbp\ProfileAudit::class)->run($this->business());

        $this->post($this->at('change'), ['field' => 'primary_category', 'value' => 'Event planner'])->assertSessionHasErrors('confirmed');
        $this->post($this->at('change'), ['field' => 'primary_category', 'value' => 'Event planner', 'confirmed' => '1'])->assertSessionHas('status', 'success');
        $task = AgencySeoTask::query()->where('rule_id', 'GBP-REQUEST')->firstOrFail();
        $this->assertSame([], $this->profile->writes);

        $this->post($this->at('approve', [$task->uid]), ['token' => $task->token()])->assertSessionHas('status', 'success');
        $this->assertSame('verified', $task->fresh()->status->value, (string) $task->fresh()->failure_reason);
        $this->assertContains('categories', $this->profile->writes);
    }

    public function test_attributes_service_area_and_booking_link_are_prepared_and_sent_only_after_approval(): void
    {
        $this->enrol();
        $this->profile->attributes = ['available' => [['name' => 'attributes/wheelchair', 'label' => 'Wheelchair accessible']], 'set' => [], 'values' => []];
        $this->profile->profile['serviceArea'] = ['businessType' => 'CUSTOMER_AND_BUSINESS_LOCATION', 'places' => ['placeInfos' => []]];
        app(\App\Library\AgencySeo\Gbp\ProfileAudit::class)->run($this->business());

        $this->post($this->at('change'), ['field' => 'attributes', 'attributes' => ['attributes/wheelchair' => '1']])->assertSessionHas('status', 'success');
        $this->post($this->at('change'), ['field' => 'service_area', 'places' => [['name' => 'Toronto', 'place_id' => 'ChIJpTvG15DL1IkRd8S0KlBVNTI']]])->assertSessionHas('status', 'success');
        $this->post($this->at('change'), ['field' => 'appointment', 'value' => 'https://snapbooth.test/book'])->assertSessionHas('status', 'success');
        $this->assertSame([], $this->profile->writes);

        foreach (AgencySeoTask::query()->where('rule_id', 'GBP-REQUEST')->get() as $task) {
            $this->post($this->at('approve', [$task->uid]), ['token' => $task->token()])->assertSessionHas('status', 'success');
            $this->assertSame('verified', $task->fresh()->status->value, $task->title.': '.$task->fresh()->failure_reason);
        }
    }

    public function test_the_owner_must_authorize_autopilot_and_can_stop_and_pause(): void
    {
        $this->enrol('autopilot');
        $this->post($this->at('authorize'), ['operation' => 'post', 'limit' => 1, 'consent_note' => 'I agreed today in this account', 'confirmed' => '1'])->assertSessionHas('status', 'success');
        $this->assertSame(1, GbpAutopilotAuthorization::query()->whereNull('revoked_at')->count());
        $this->post($this->at('revoke'), ['operation' => 'post'])->assertRedirect();
        $this->assertSame(0, GbpAutopilotAuthorization::query()->whereNull('revoked_at')->count());

        $this->post($this->at('pause'), ['pause' => 1])->assertSessionHas('status', 'success');
        $this->get($this->at('show'))->assertOk()->assertSee('Resume automation')->assertSee('Automation is paused.');
    }

    public function test_autopilot_explains_what_blocks_it_and_tells_the_owner_once(): void
    {
        $this->enrol('autopilot');
        $this->refresh();
        $this->refresh();
        $this->get($this->at('show'))->assertOk()->assertSee('What is stopping automation')->assertSee('nothing has been authorized');
        $this->assertSame(1, Notifications::query()->where('message', 'like', 'Google automation is blocked%')->count());
    }

    public function test_it_is_closed_to_strangers_other_plans_and_businesses_with_an_agency(): void
    {
        $this->enrol();
        $other = $this->createAgencyManagedClient(clientBusinessName: 'Other Client', clientWorkspaceName: 'Other', agencyBusinessName: 'Rival Biz', agencyWorkspaceName: 'Rival');
        $this->authenticateAs($other['agencyOwner']);
        $this->get($this->at('show'))->assertNotFound();
        $this->post($this->at('settings'), ['mode' => 'manual'])->assertNotFound();

        // An agency taking it on again ends self-management.
        $this->authenticateAs($this->ctx['clientOwner']);
        AgencyClientWorkspaceRelationship::query()->where('client_workspace_id', $this->ctx['clientWorkspace']->id)
            ->update(['status' => AgencyClientRelationshipStatus::Active->value]);
        $this->assertNull(app(SelfManaged::class)->link($this->business()));
        $this->post($this->at('settings'), ['mode' => 'manual'])->assertNotFound();

        AgencyClientWorkspaceRelationship::query()->update(['status' => AgencyClientRelationshipStatus::Terminated->value]);
        DB::table('businesses')->where('id', $this->business()->id)->update(['status' => \App\Enums\Business\BusinessStatus::Inactive->value]);
        $this->get($this->at('show'))->assertNotFound();
    }

    public function test_report_figures_are_read_live_shown_in_browser_and_pdf_and_never_stored(): void
    {
        $this->enrol();
        $this->publishing->summaries[self::LOCATION] = ['count' => 41, 'average' => 4.7];
        $before = DB::table('agency_seo_reports')->get()->toJson();

        $figures = app(Performance::class)->section($this->business()->workspace, $this->business(), now()->subMonthNoOverflow()->startOfMonth());
        $this->assertSame(41, $figures['review_count']);
        $html = view('customer.agency._report-google', ['gbp' => $figures])->render();
        $this->assertStringContainsString('4.7', $html);
        $pdf = ReportPdf::render(['brand' => ['name' => 'Snap', 'accent' => '#2563eb'], 'business_name' => 'Snap Booth Co', 'month_label' => 'November 2026',
            'keywords' => [], 'google_posts' => 0, 'google_photos' => 0, 'google_replies' => 0, 'reviews_requested' => 0, 'events_done' => 0, 'next_actions' => [], 'gbp' => $figures]);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringContainsString('Google Business Profile', $pdf);

        $this->assertSame($before, DB::table('agency_seo_reports')->get()->toJson());
        $this->assertNull(Cache::get('gbp-report:v1:nothing'));
        $this->get($this->at('show').'?report=1')->assertOk()->assertSee('Performance on Google');
    }

    private function business(): \App\Models\Business
    {
        return $this->ctx['clientBusiness']->fresh();
    }

    private function enrol(string $mode = 'assisted'): void
    {
        GbpAutomationSetting::query()->create(['agency_workspace_id' => $this->business()->workspace_id, 'business_id' => $this->business()->id,
            'mode' => $mode, 'options' => []]);
    }

    private function refresh(): void
    {
        app(\App\Library\AgencySeo\ClientRefresher::class)->refresh($this->business()->workspace, $this->business());
    }

    private function at(string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.gbp-automation.'.$route, array_merge([$this->ctx['clientWorkspace']->uid, $this->ctx['clientBusiness']->uid], $extra));
    }
}
