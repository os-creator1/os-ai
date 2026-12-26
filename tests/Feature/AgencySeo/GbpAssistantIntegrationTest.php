<?php

namespace Tests\Feature\AgencySeo;

use App\Library\Assistant\AssistantToolRegistry;
use App\Library\Assistant\Modules\AssistantToolProvider;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoTask;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/**
 * The Google tools through the real assistant engine (discovery, prepare, confirm). The engine ships separately, so
 * these run only where it is installed; without it the provider is not registered.
 */
class GbpAssistantIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCustomerContextFixtures;
    use GbpScenario;

    private Business $agencyBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        if (! interface_exists(AssistantToolProvider::class)) {
            $this->markTestSkipped('The shared assistant engine is not installed.');
        }
        $this->setUpGbp();
        // The engine rolls new modules out one at a time.
        config(['grove.api_enabled' => true, 'gbp_autopilot.ai_actions.enabled' => true, 'grove.enabled_modules' => ['*']]);
        $this->agencyBusiness = $this->ctx['agencyBusiness'];
        $this->authenticateAs($this->ctx['agencyOwner']);
    }

    protected function tearDown(): void
    {
        if (isset($this->ctx)) {
            $this->tearDownGbp();
        }
        parent::tearDown();
    }

    public function test_the_google_tools_are_offered_to_the_agency_only_when_switched_on(): void
    {
        $keys = collect($this->getJson($this->grove('capabilities'))->assertOk()->json('capabilities'))->pluck('key');
        foreach (['gbp_unanswered_reviews', 'gbp_competitor_gaps', 'gbp_needs_attention', 'gbp_prepare_posts', 'gbp_schedule_month',
            'gbp_change_hours', 'gbp_holiday_hours', 'gbp_improve_description', 'gbp_draft_service_descriptions'] as $key) {
            $this->assertContains($key, $keys);
        }

        config(['gbp_autopilot.ai_actions.enabled' => false]);
        $keys = collect($this->getJson($this->grove('capabilities'))->json('capabilities'))->pluck('key');
        $this->assertSame([], $keys->filter(fn (string $k) => str_starts_with($k, 'gbp_'))->values()->all());
        $this->assertNotNull(app(AssistantToolRegistry::class)->action('gbp_prepare_posts'));
    }

    public function test_reads_answer_from_stored_records_for_the_agencys_clients_only(): void
    {
        $this->setReviews($this->review('r1', 2, 'Cold pizza and late'));
        $this->refresh();

        $reviews = $this->read('gbp_unanswered_reviews')->assertOk()->getContent();
        $this->assertStringContainsString('Snap Booth Co', $reviews);
        $this->assertStringNotContainsString('Cold pizza', $reviews);
        $attention = $this->read('gbp_needs_attention')->assertOk()->getContent();
        $this->assertStringContainsString('Snap Booth Co', $attention);
        $this->assertStringContainsString('review', $attention);
        $this->read('gbp_competitor_gaps', ['client' => 'Snap Booth'])->assertOk();
    }

    public function test_preparing_a_post_only_queues_it_and_every_client_is_left_to_the_agency_assistant(): void
    {
        $this->refresh();
        $date = now()->addDays(3)->toDateString();
        $this->prepare('gbp_prepare_posts', ['client' => 'all clients', 'date' => $date])->assertStatus(422);
        $action = $this->prepare('gbp_prepare_posts', ['date' => $date])->assertCreated()->json('proposal');
        $this->assertSame(0, AgencySeoContent::query()->whereDate('scheduled_for', $date)->count(), 'Previewing writes nothing.');

        $this->confirm($action)->assertOk()->assertJsonPath('state', 'completed');

        $this->assertSame(1, AgencySeoContent::query()->where('type', 'gbp_post')->whereDate('scheduled_for', $date)->count());
        $this->assertSame([], $this->publishing->writes());
        $this->assertSame([], $this->profile->writes);
    }

    public function test_holiday_hours_and_a_description_become_approval_tasks_not_google_writes(): void
    {
        $this->refresh();
        $this->prepare('gbp_holiday_hours', ['client' => 'Snap', 'dates' => [['date' => '2026-12-25', 'closed' => true]]])->assertStatus(422);
        $this->profile->profile['regularHours'] = ['periods' => [['openDay' => 'MONDAY', 'closeDay' => 'MONDAY', 'openTime' => ['hours' => 9], 'closeTime' => ['hours' => 17]]]];
        app(\App\Library\AgencySeo\Gbp\ProfileAudit::class)->run($this->ctx['clientBusiness']->fresh());
        $hours = $this->prepare('gbp_holiday_hours', ['client' => 'Snap Booth Co', 'dates' => [['date' => '2026-12-25', 'closed' => true]]])
            ->assertCreated()->json('proposal');
        $done = $this->confirm($hours)->assertOk();
        $this->assertSame('completed', $done->json('state'), $done->getContent());
        $text = $this->prepare('gbp_improve_description', ['client' => 'Snap'])->assertCreated()->json('proposal');
        $this->confirm($text)->assertOk()->assertJsonPath('state', 'completed');

        $this->assertSame(2, AgencySeoTask::query()->where('rule_id', 'GBP-REQUEST')->where('status', 'awaiting_approval')->count());
        $this->assertSame([], $this->profile->writes);
    }

    public function test_missing_details_are_asked_for_and_unknown_names_are_not_guessed(): void
    {
        $this->refresh();
        $this->prepare('gbp_holiday_hours', ['client' => 'Snap Booth Co'])->assertStatus(422);
        $this->prepare('gbp_improve_description', ['client' => 'Someone Else Ltd'])->assertStatus(422);
        $this->assertSame(0, AgencySeoTask::query()->where('rule_id', 'GBP-REQUEST')->count());
    }

    public function test_the_client_itself_is_not_offered_the_agency_tools_and_another_agency_sees_nothing(): void
    {
        $this->authenticateAs($this->ctx['clientOwner']);
        $url = route('customer.workspaces.businesses.grove.capabilities', [$this->ctx['clientWorkspace']->uid, $this->ctx['clientBusiness']->uid]);
        $keys = collect($this->getJson($url)->assertOk()->json('capabilities'))->pluck('key');
        $this->assertSame([], $keys->filter(fn (string $k) => str_starts_with($k, 'gbp_'))->values()->all());

        $other = $this->createAgencyManagedClient(clientBusinessName: 'Other Client', clientWorkspaceName: 'Other', agencyBusinessName: 'Rival Biz', agencyWorkspaceName: 'Rival');
        $this->authenticateAs($other['agencyOwner']);
        $mine = fn (string $route, array $extra = []) => route('customer.workspaces.businesses.grove.'.$route, array_merge([$other['agencyWorkspace']->uid, $other['agencyBusiness']->uid], $extra));
        $body = $this->postJson($mine('reads', ['gbp_needs_attention']), ['args' => []])->assertOk()->getContent();
        $this->assertStringNotContainsString('Snap Booth', $body);
        $this->postJson($mine('actions.prepare'), ['tool' => 'gbp_prepare_posts', 'args' => ['client' => 'Snap Booth Co'], 'client_request_id' => (string) Str::uuid()])
            ->assertStatus(422);
    }

    private function grove(string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.grove.'.$route, array_merge([$this->ctx['agencyWorkspace']->uid, $this->agencyBusiness->uid], $extra));
    }

    private function read(string $tool, array $args = []): TestResponse
    {
        return $this->postJson($this->grove('reads', [$tool]), ['args' => $args]);
    }

    private function prepare(string $tool, array $args): TestResponse
    {
        return $this->postJson($this->grove('actions.prepare'), ['tool' => $tool, 'args' => $args, 'client_request_id' => (string) Str::uuid()]);
    }

    private function confirm(array $action): TestResponse
    {
        return $this->postJson($this->grove('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']]);
    }
}
