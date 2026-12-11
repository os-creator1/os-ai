<?php

namespace Tests\Feature\Snippets;

use App\Enums\Automation\Workflow\EnrollmentStatus;
use App\Library\Automation\Workflow\Contracts\EnrollmentService;
use App\Library\Automation\Workflow\Runtime\WorkflowAdvancer;
use App\Models\Business;
use App\Models\Contacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Workflow\Actions\Support\BuildsActionWorkflows;
use Tests\Feature\Automations\Workflow\Runtime\Support\BuildsWorkflows;
use Tests\Feature\Snippets\Concerns\SnippetFixtures;
use Tests\TestCase;

/**
 * "Recheck & resume" through the REAL authenticated route, bound to the exact open
 * fill-values task and the step it is waiting at. The send core is doubled.
 */
class SnippetRecheckRouteTest extends TestCase
{
    use RefreshDatabase;
    use SnippetFixtures, \Tests\Feature\Automations\Concerns\CreatesAutomationFixtures {
        SnippetFixtures::ensureRequiredAppConfigRowsExist insteadof \Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
        SnippetFixtures::platformAdminId insteadof \Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
        SnippetFixtures::createCustomer insteadof \Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
        SnippetFixtures::businessAttributes insteadof \Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
        SnippetFixtures::createBusinessWithWorkspace insteadof \Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
        SnippetFixtures::assignPaidPlanFixture insteadof \Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
    }
    use BuildsWorkflows;
    use BuildsActionWorkflows;

    private function url($workspace, $business, string $taskUid): string
    {
        return route('customer.workspaces.businesses.crm.tasks.recheck', [$workspace->uid, $business->uid, $taskUid]);
    }

    private function step(string $snippetUid): array
    {
        return ['key' => (string) Str::uuid(), 'type' => 'send_sms', 'config' => ['source' => 'snippet', 'snippet_uid' => $snippetUid, 'snippet_sync' => '1']];
    }

    private function giveName(Contacts $contact, string $first): void
    {
        $field = \App\Models\ContactGroupFields::query()->firstOrCreate(
            ['contact_group_id' => $contact->group_id, 'tag' => 'FIRST_NAME'],
            ['label' => 'First Name', 'type' => 'text', 'visible' => true, 'required' => false],
        );
        \App\Models\ContactsCustomField::query()->updateOrCreate(['contact_id' => $contact->id, 'field_id' => $field->id], ['value' => $first]);
    }

    /** @return array{0: Business, 1: object, 2: object, 3: Contacts} */
    private function parked(int $steps = 1): array
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->sendableChannel($business);
        Http::preventStrayRequests();
        $snippet = $this->snippet($business, ['sms_body' => 'Hi {{contact_first_name}}, see you soon.']);
        $contact = $this->crmContact($business);

        $nodes = [];
        for ($i = 0; $i < $steps; $i++) {
            $nodes[] = $this->step($snippet->uid);
        }
        [$workflow] = $this->publishWorkflow($business, [...$nodes, $this->endStep()]);
        $enrollment = app(EnrollmentService::class)->enroll($workflow, $contact, (string) $contact->id);
        app(WorkflowAdvancer::class)->advance($enrollment);
        $this->authenticateAs($customer);

        return [$business, $workspace, $enrollment->fresh(), $contact];
    }

    private function openTask(int $enrollmentId): object
    {
        return DB::table('contact_tasks')->where('enrollment_id', $enrollmentId)->where('kind', 'fill_values')->where('status', 'open')->sole();
    }

    public function test_still_missing_then_corrected_resumes_with_one_send_and_a_repeat_click_changes_nothing(): void
    {
        [$business, $workspace, $enrollment, $contact] = $this->parked();
        $core = $this->captureSendCore(1);
        $task = $this->openTask($enrollment->id);

        $this->post($this->url($workspace, $business, $task->uid))->assertRedirect()->assertSessionHas('status', fn ($m) => str_starts_with($m, 'Still missing'));
        $this->assertSame(0, $core->count());
        $this->assertSame(EnrollmentStatus::Waiting, $enrollment->fresh()->status);

        $this->giveName($contact, 'Dana');
        $this->post($this->url($workspace, $business, $task->uid))->assertSessionHas('status', 'Everything is filled in. The message is being sent.');
        $this->assertSame(1, $core->count(), 'Exactly one send.');
        $this->assertSame('Hi Dana, see you soon.', $core->lastPayload()['message']);
        $this->assertSame(EnrollmentStatus::Completed, $enrollment->fresh()->status);

        // Repeat click: not "resumed" again, nothing re-sent.
        $this->post($this->url($workspace, $business, $task->uid))->assertSessionHas('status', 'This step is no longer waiting.');
        $this->assertSame(1, $core->count());
    }

    public function test_a_stale_task_for_step_a_cannot_wake_the_enrollment_now_waiting_at_step_b(): void
    {
        [$business, $workspace, $enrollment, $contact] = $this->parked(2);
        $core = $this->captureSendCore(null);
        $taskA = $this->openTask($enrollment->id);

        // Fill the value, resume step A legitimately; step B then parks on a different value-less state.
        // Simulate by moving the SAME enrollment to step B waiting (a second task/run exists for B).
        $this->giveName($contact, 'Dana');
        $this->post($this->url($workspace, $business, $taskA->uid))->assertSessionHas('status', 'Everything is filled in. The message is being sent.');
        $this->assertSame(2, $core->count(), 'A and B both resolve once the name exists');

        // Re-park the enrollment at step B by hand: remove the name, rebuild a waiting run + task for B.
        $nodeB = DB::table('automation_step_runs')->where('enrollment_id', $enrollment->id)->orderByDesc('id')->value('node_id');
        $this->assertNotSame((int) $taskA->node_id, (int) $nodeB);

        DB::table('automation_enrollments')->where('id', $enrollment->id)->update(['status' => EnrollmentStatus::Waiting->value, 'resume_at' => null, 'current_node_id' => $nodeB]);
        DB::table('automation_step_runs')->where('enrollment_id', $enrollment->id)->where('node_id', $nodeB)
            ->update(['status' => 'waiting', 'wait_reason' => 'missing_values', 'wait_detail' => json_encode(['missing' => []])]);
        $before = $core->count();

        $this->post($this->url($workspace, $business, $taskA->uid))->assertSessionHas('status', 'This step is no longer waiting.');

        $this->assertSame(EnrollmentStatus::Waiting, $enrollment->fresh()->status, 'B is still waiting');
        $this->assertSame((int) $nodeB, (int) $enrollment->fresh()->current_node_id);
        $this->assertSame('waiting', DB::table('automation_step_runs')->where('enrollment_id', $enrollment->id)->where('node_id', $nodeB)->value('status'));
        $this->assertSame($before, $core->count(), 'The stale action queued and sent nothing.');
    }

    public function test_a_task_from_another_business_is_a_404(): void
    {
        [$business, $workspace, $enrollment] = $this->parked();
        $task = $this->openTask($enrollment->id);
        [, $otherBusiness, $otherWorkspace] = $this->crmTenant('Other Co', 'Other');

        $this->post($this->url($otherWorkspace, $otherBusiness, $task->uid))->assertNotFound();
    }
}
