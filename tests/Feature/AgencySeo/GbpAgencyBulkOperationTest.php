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
}
