<?php

namespace Tests\Feature\AgencySeo;

use App\Enums\Business\BusinessServiceMode;
use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\ClientRefresher;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\TaskRunner;
use App\Library\AgencySeo\TaskStatus;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoActivity;
use App\Models\AgencySeoSetting;
use App\Models\AgencySeoTask;
use App\Models\BusinessLocalSeoSetting;
use App\Models\BusinessLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** The Agency SEO engine: reconciliation, the approval queue, execution, and what stops it. */
class AutomationTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        // A saved review link, so "turn on review requests" can be proposed.
        $location = BusinessLocation::create([
            'business_id' => $this->ctx['clientBusiness']->id, 'name' => 'Main', 'service_mode' => BusinessServiceMode::Storefront,
            'address_line_1' => '1 Main St', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1', 'country_code' => 'CA',
            'public_address' => true, 'is_primary' => true, 'latitude' => 43.65, 'longitude' => -79.38,
        ]);
        DB::table('seo_location_review_links')->insert(['uid' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $this->ctx['clientBusiness']->id,
            'business_location_id' => $location->id, 'review_url' => 'https://g.page/r/abc/review', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function refresh(): void
    {
        app(ClientRefresher::class)->refresh($this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness']->fresh());
    }

    private function task(string $rule): ?AgencySeoTask
    {
        return AgencySeoTask::query()->where('rule_id', $rule)->first();
    }

    private function approve(AgencySeoTask $task, ?string $token = null): void
    {
        app(Approvals::class)->approve($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $task->uid, $token ?? $task->token());
    }

    public function test_refreshing_twice_creates_each_task_once(): void
    {
        $this->refresh();
        $first = AgencySeoTask::query()->count();
        $this->assertGreaterThan(0, $first);
        $this->assertNotNull($this->task('GBP-CONNECT'));

        $this->refresh();
        $this->assertSame($first, AgencySeoTask::query()->count());
    }

    public function test_a_rejected_recommendation_is_not_raised_again(): void
    {
        $this->refresh();
        $task = $this->task('REV-AUTO');
        app(Approvals::class)->reject($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $task->uid, 'No thanks');
        $this->refresh();

        $this->assertSame(TaskStatus::Rejected, $task->fresh()->status);
        $this->assertSame(1, AgencySeoTask::query()->where('rule_id', 'REV-AUTO')->count());
    }

    public function test_approval_runs_once_and_can_be_rolled_back(): void
    {
        $this->refresh();
        $task = $this->task('REV-AUTO');
        $this->assertSame(TaskStatus::AwaitingApproval, $task->status);
        $business = $this->ctx['clientBusiness'];
        $this->assertFalse((bool) BusinessLocalSeoSetting::for($business)->auto_review_requests);

        $this->approve($task); // the test queue is synchronous
        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
        $this->assertTrue((bool) BusinessLocalSeoSetting::for($business)->auto_review_requests);
        $this->assertSame(1, AgencySeoActivity::query()->where('action', 'completed')->count());

        try {
            $this->approve($task->fresh());
            $this->fail('A second approval must be refused.');
        } catch (ExecutionRefused) {
        }
        app(TaskRunner::class)->run($task->id);
        $this->assertSame(1, AgencySeoActivity::query()->where('action', 'completed')->count());

        app(Approvals::class)->rollback($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $task->uid);
        $this->assertFalse((bool) BusinessLocalSeoSetting::for($business)->auto_review_requests);
        $this->assertSame(TaskStatus::RolledBack, $task->fresh()->status);
    }

    public function test_a_stale_token_and_a_foreign_agency_change_nothing(): void
    {
        $this->refresh();
        $task = $this->task('REV-AUTO');
        try {
            $this->approve($task, 'stale');
            $this->fail('Stale token accepted.');
        } catch (ExecutionRefused) {
        }

        $other = $this->createAgencyManagedClient(clientBusinessName: 'Else', clientWorkspaceName: 'Else W', agencyWorkspaceName: 'Other Agency');
        foreach ([[$other['agencyOwner']->user, $other['agencyWorkspace']], [$other['agencyOwner']->user, $this->ctx['agencyWorkspace']],
            [$this->ctx['clientOwner']->user, $this->ctx['agencyWorkspace']]] as [$user, $agency]) {
            try {
                app(Approvals::class)->approve($user, $agency->fresh(), $task->uid, $task->token());
                $this->fail('A foreign actor approved.');
            } catch (ExecutionRefused) {
            }
        }
        $this->assertSame(TaskStatus::AwaitingApproval, $task->fresh()->status);
    }

    public function test_an_approval_of_something_that_changed_is_not_executed(): void
    {
        Queue::fake();
        $this->refresh();
        $task = $this->task('REV-AUTO');
        $this->approve($task);
        // The client switched it on themselves before the job ran.
        BusinessLocalSeoSetting::query()->create(['business_id' => $this->ctx['clientBusiness']->id, 'auto_review_requests' => true]);

        app(TaskRunner::class)->run($task->id);

        $this->assertSame(TaskStatus::Superseded, $task->fresh()->status);
        $this->assertSame(0, AgencySeoActivity::query()->where('action', 'completed')->count());
    }

    public function test_the_emergency_pause_refuses_approval_and_holds_approved_work(): void
    {
        Queue::fake();
        $this->refresh();
        $task = $this->task('REV-AUTO');
        $this->approve($task);
        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->ctx['agencyWorkspace']->id, 'paused_at' => now()]);

        app(TaskRunner::class)->run($task->id);
        $this->assertSame(TaskStatus::Approved, $task->fresh()->status);
        $this->assertFalse((bool) BusinessLocalSeoSetting::for($this->ctx['clientBusiness'])->auto_review_requests);

        AgencySeoSetting::query()->update(['paused_at' => null]);
        app(TaskRunner::class)->sweep();
        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
    }

    public function test_unlinking_a_client_closes_their_work_and_switches_off_what_the_agency_switched_on(): void
    {
        $this->refresh();
        $this->approve($this->task('REV-AUTO'));
        $link = $this->ctx['relationship'];

        app(AgencyClientRelationshipManager::class)->terminate((int) $this->ctx['agencyOwner']->user_id, $link, 'Contract ended');

        $this->assertFalse((bool) BusinessLocalSeoSetting::for($this->ctx['clientBusiness'])->auto_review_requests);
        $this->assertSame(0, AgencySeoTask::query()->whereIn('status', [TaskStatus::AwaitingApproval->value, TaskStatus::Blocked->value])->count());
    }
}
