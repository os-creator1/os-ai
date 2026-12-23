<?php

namespace Tests\Feature\AgencySeo;

use App\Library\AgencySeo\Handling;
use App\Library\AgencySeo\Research\KeywordDataProvider;
use App\Library\AgencySeo\SpendGate;
use App\Library\AgencySeo\TaskStatus;
use App\Models\AgencySeoReportRecord;
use App\Models\AgencySeoTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AgencySeo\Concerns\AgencySeoScenario;
use Tests\Feature\AgencySeo\Concerns\FakeKeywordData;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** A linked client, driven only by the scheduler and the approval queue, through to the monthly report. */
class LifecycleTest extends TestCase
{
    use AgencySeoScenario;
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/Concerns/FakeProviders.php';
        $this->setUpScenario();
        $this->hostedSite();
        Http::fake(['https://snapbooth.test/*' => fn ($request) => Http::response((string) app(\App\Library\AgencySeo\Sites\SitePublisher::class)->rendered('snap', parse_url($request->url(), PHP_URL_PATH)))]);
    }

    protected function tearDown(): void
    {
        $this->tearDownScenario();
        parent::tearDown();
    }

    public function test_link_to_audit_research_approval_execution_verification_and_report(): void
    {
        $agency = $this->ctx['agencyWorkspace'];
        $business = $this->ctx['clientBusiness'];
        config(['agency_seo.research.enabled' => true]);
        $this->app->instance(KeywordDataProvider::class, $data = new FakeKeywordData);
        app(SpendGate::class)->authorize($this->ctx['agencyOwner']->user, $agency->fresh(), $business, SpendGate::KEYWORD_RESEARCH, [], 1_000_000);

        // The scheduler finds the linked client and audits, researches and prepares on its own.
        $this->artisan('agency-seo:run', ['step' => 'plan'])->assertSuccessful();

        $this->assertSame(1, $data->calls);
        $tasks = AgencySeoTask::query()->where('business_id', $business->id)->get();
        $handling = $tasks->groupBy(fn ($t) => Handling::of($t))->map->count();
        $this->assertGreaterThan(0, $handling->get('approval', 0));
        $this->assertGreaterThan(0, $handling->get('credentials', 0), 'Unconnected things are reported, not hidden.');

        // One queue, one owner decision per item; nothing public had happened before it.
        $this->assertSame(0, \App\Models\AgencySeoSiteChange::query()->count());
        $this->authenticateAs($this->ctx['agencyOwner']);
        $queue = $this->get(route('customer.workspaces.agency.seo.approvals', [$agency->uid]))->assertOk();
        $queue->assertSee('Prepared: runs automatically when you approve')->assertSee('Preview on site');
        $items = $tasks->filter(fn ($t) => $t->status === TaskStatus::AwaitingApproval && in_array($t->action_type, ['site_meta', 'content'], true)
            && ($t->payload['type'] ?? '') !== 'gbp_post')->map(fn ($t) => $t->uid.'|'.$t->token())->values()->all();
        $this->assertGreaterThan(1, count($items));
        $this->post(route('customer.workspaces.agency.seo.tasks.bulk', [$agency->uid]), ['items' => $items, 'do' => 'approve'])->assertRedirect();

        $executed = AgencySeoTask::query()->whereIn('uid', array_map(fn ($i) => explode('|', $i)[0], $items))->get();
        $verified = $executed->where('status', TaskStatus::Verified);
        $this->assertGreaterThan(1, $verified->count(), $executed->pluck('failure_reason')->implode(' | '));
        foreach ($executed->whereNotIn('status', [TaskStatus::Verified]) as $task) {
            $this->assertNotNull($task->failure_reason ?? $task->scheduled_for, 'Anything not verified says why: '.$task->title);
        }

        // The report records what was actually done.
        $this->travelTo(now()->addMonthNoOverflow()->startOfMonth()->addDays(2));
        $this->artisan('agency-seo:run', ['step' => 'reports'])->assertSuccessful();
        $report = AgencySeoReportRecord::query()->where('business_id', $business->id)->firstOrFail();
        $this->get(route('customer.workspaces.agency.seo.client.pdf', [$agency->uid, $business->uid, 'month' => $report->month]))->assertOk();
        $this->assertStringContainsString($verified->first()->title, json_encode($report->data, JSON_UNESCAPED_SLASHES));
        foreach (['overview', 'profile', 'rankings', 'website', 'reviews', 'competitors', 'content', 'connections', 'activity'] as $tab) {
            $this->get(route('customer.workspaces.agency.seo.client', [$agency->uid, $business->uid, 'tab' => $tab]))->assertOk();
        }
        foreach (['index', 'clients', 'rankings', 'keywords', 'content', 'reviews', 'reports', 'activity', 'automation'] as $screen) {
            $this->get(route('customer.workspaces.agency.seo.'.$screen, [$agency->uid]))->assertOk();
        }
    }
}
