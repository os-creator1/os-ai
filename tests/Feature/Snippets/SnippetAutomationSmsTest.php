<?php

namespace Tests\Feature\Snippets;

use App\Enums\Automation\Workflow\EnrollmentStatus;
use App\Library\Automation\Workflow\Contracts\EnrollmentService;
use App\Library\Automation\Workflow\Runtime\WorkflowAdvancer;
use App\Library\Snippets\MessageSnippetManager;
use App\Library\Snippets\SnippetStepContent;
use App\Library\Snippets\SnippetWaitService;
use App\Models\Business;
use App\Models\ContactGroupFields;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\MessageSnippet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
use Tests\Feature\Automations\Workflow\Actions\Support\BuildsActionWorkflows;
use Tests\Feature\Automations\Workflow\Runtime\Support\BuildsWorkflows;
use Tests\TestCase;

/**
 * Send SMS steps in "Write new" and "Use a snippet" modes, run through the real
 * advancer with the send core doubled: nothing real is ever sent.
 */
class SnippetAutomationSmsTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAutomationFixtures;
    use BuildsWorkflows;
    use BuildsActionWorkflows;

    private function tenant(): Business
    {
        [, $business] = $this->entitledTenant();
        $this->sendableChannel($business);
        Http::preventStrayRequests();

        return $business;
    }

    private function snip(Business $business, string $body, array $extra = []): MessageSnippet
    {
        return app(MessageSnippetManager::class)->create($business, $extra + [
            'name' => 'S' . uniqid(), 'shortcut' => 's' . strtolower(substr(uniqid(), -8)), 'sms_enabled' => 1, 'sms_body' => $body,
        ]);
    }

    private function runStep(Business $business, array $config, ?Contacts $contact = null): array
    {
        [$workflow] = $this->publishWorkflow($business, [$this->snipStep($config), $this->endStep()]);
        $contact ??= $this->contactFor($business);
        $enrollment = app(EnrollmentService::class)->enroll($workflow, $contact, (string) $contact->id);
        app(WorkflowAdvancer::class)->advance($enrollment);

        return [$enrollment->fresh(), $contact, $workflow];
    }

    private function snipStep(array $config): array
    {
        return ['key' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'send_sms', 'config' => $config];
    }

    private function giveName(Contacts $contact, string $first): void
    {
        $field = ContactGroupFields::query()->firstOrCreate(
            ['contact_group_id' => $contact->group_id, 'tag' => 'FIRST_NAME'],
            ['label' => 'First Name', 'type' => 'text', 'visible' => true, 'required' => false],
        );
        ContactsCustomField::query()->updateOrCreate(['contact_id' => $contact->id, 'field_id' => $field->id], ['value' => $first]);
    }

    public function test_write_new_mode_resolves_variables_at_execution_time(): void
    {
        $business = $this->tenant();
        $contact = $this->contactFor($business);
        $this->giveName($contact, 'Dana');
        $core = $this->captureSendCore(1);

        [$enrollment] = $this->runStep($business, ['source' => 'write', 'body' => 'Hi {{contact_first_name}}!'], $contact);

        $this->assertSame(EnrollmentStatus::Completed, $enrollment->status);
        $this->assertSame('Hi Dana!', $core->lastPayload()['message']);
    }

    public function test_a_legacy_step_without_source_is_untouched(): void
    {
        $business = $this->tenant();
        $core = $this->captureSendCore(1);

        [$enrollment] = $this->runStep($business, ['body' => 'Plain legacy text']);
        $this->assertSame('Plain legacy text', $core->lastPayload()['message']);
        $this->assertSame(EnrollmentStatus::Completed, $enrollment->status);
    }

    public function test_synced_step_uses_the_current_snippet_but_a_snapshot_step_keeps_its_copy(): void
    {
        $business = $this->tenant();
        $snippet = $this->snip($business, 'Version one', ['first_name_fallback' => 'there']);
        $snapshot = SnippetStepContent::snapshotOf($snippet);
        $syncedConfig = ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '1'];
        $frozenConfig = ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '0', 'snippet_snapshot' => json_encode($snapshot)];

        [$syncedWf] = $this->publishWorkflow($business, [$this->snipStep($syncedConfig), $this->endStep()]);
        [$frozenWf] = $this->publishWorkflow($business, [$this->snipStep($frozenConfig), $this->endStep()]);

        // The snippet is edited AFTER both steps were published.
        app(MessageSnippetManager::class)->update($business, $snippet, ['name' => $snippet->name, 'shortcut' => $snippet->shortcut, 'sms_enabled' => 1, 'sms_body' => 'Version two']);

        $core = $this->captureSendCore(2);
        foreach ([$syncedWf, $frozenWf] as $wf) {
            $c = $this->contactFor($business);
            $e = app(EnrollmentService::class)->enroll($wf, $c, (string) $c->id);
            app(WorkflowAdvancer::class)->advance($e);
        }

        $this->assertSame(['Version two', 'Version one'], array_column($core->payloads, 'message'));
    }

    public function test_a_snapshot_step_keeps_working_after_the_snippet_is_deleted_but_a_synced_one_is_surfaced_before_delivery(): void
    {
        $business = $this->tenant();
        $snippet = $this->snip($business, 'Saved copy');
        $frozen = ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '0', 'snippet_snapshot' => json_encode(SnippetStepContent::snapshotOf($snippet))];
        $synced = ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '1'];
        [$frozenWf] = $this->publishWorkflow($business, [$this->snipStep($frozen), $this->endStep()]);
        [$syncedWf] = $this->publishWorkflow($business, [$this->snipStep($synced), $this->endStep()]);

        app(MessageSnippetManager::class)->delete($business, $snippet);

        $core = $this->captureSendCore(1);
        $c1 = $this->contactFor($business);
        $e1 = app(EnrollmentService::class)->enroll($frozenWf, $c1, (string) $c1->id);
        app(WorkflowAdvancer::class)->advance($e1);
        $this->assertSame(EnrollmentStatus::Completed, $e1->fresh()->status);
        $this->assertSame('Saved copy', $core->lastPayload()['message']);

        $c2 = $this->contactFor($business);
        $e2 = app(EnrollmentService::class)->enroll($syncedWf, $c2, (string) $c2->id);
        app(WorkflowAdvancer::class)->advance($e2);
        $this->assertSame(1, $core->count(), 'The synced step with a deleted snippet sent nothing.');
        $this->assertNotSame(EnrollmentStatus::Completed, $e2->fresh()->status);
        $this->assertStringContainsString('snippet_missing', (string) DB::table('automation_step_runs')->where('enrollment_id', $e2->id)->where('node_type', 'send_sms')->value('safe_error_summary'));
    }

    public function test_publishing_a_step_linked_to_a_missing_or_foreign_snippet_is_refused(): void
    {
        $business = $this->tenant();
        [, $other] = $this->entitledTenant();
        $foreign = $this->snip($other, 'Foreign');

        foreach (['00000000-0000-4000-8000-000000000000', $foreign->uid] as $uid) {
            try {
                $this->publishWorkflow($business, [$this->snipStep(['source' => 'snippet', 'snippet_uid' => $uid, 'snippet_sync' => '1']), $this->endStep()]);
                $refused = false;
            } catch (\Illuminate\Validation\ValidationException) {
                $refused = true;
            }
            $this->assertTrue($refused, 'Publishing must be refused for snippet ' . $uid);
        }
    }

    public function test_an_email_only_snippet_cannot_back_an_sms_step(): void
    {
        $business = $this->tenant();
        $emailOnly = app(MessageSnippetManager::class)->create($business, ['name' => 'E', 'shortcut' => 'eonly', 'email_enabled' => 1, 'email_subject' => 'S', 'email_body' => 'B']);

        $core = $this->captureSendCore(0);
        try {
            [$enrollment] = $this->runStep($business, ['source' => 'snippet', 'snippet_uid' => $emailOnly->uid, 'snippet_sync' => '1']);
            $this->assertNotSame(EnrollmentStatus::Completed, $enrollment->status);
        } catch (\Throwable) {
            // refused at publish: also correct
        }
        $this->assertSame(0, $core->count());
    }

    public function test_missing_value_waits_creates_one_task_then_correct_and_resume_sends_exactly_once(): void
    {
        $business = $this->tenant();
        $snippet = $this->snip($business, 'Hi {{contact_first_name}}, see you soon.');
        $contact = $this->contactFor($business);
        $core = $this->captureSendCore(1);

        [$enrollment] = $this->runStep($business, ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '1'], $contact);

        // Parked: nothing sent, one actionable task linked to the contact and the run.
        $this->assertSame(0, $core->count());
        $this->assertSame(EnrollmentStatus::Waiting, $enrollment->status);
        $this->assertNull($enrollment->resume_at);
        $tasks = DB::table('contact_tasks')->where('enrollment_id', $enrollment->id)->get();
        $this->assertCount(1, $tasks);
        $this->assertSame((int) $contact->id, (int) $tasks[0]->contact_id);
        $this->assertSame('open', $tasks[0]->status);
        $run = DB::table('automation_step_runs')->where('enrollment_id', $enrollment->id)->where('node_type', 'send_sms')->sole();
        $this->assertSame('waiting', $run->status);
        $this->assertSame('missing_values', $run->wait_reason);
        $this->assertStringContainsString('contact_first_name', (string) $run->wait_detail);

        // A recheck before the fix finds it still missing and changes nothing.
        $waits = app(SnippetWaitService::class);
        $this->assertSame('still_missing', $waits->recheck($business, $enrollment->id)['status']);
        $this->assertSame(0, $core->count());

        // Operator fixes the record, then rechecks.
        $this->giveName($contact, 'Dana');
        $this->assertSame('resumed', $waits->recheck($business, $enrollment->id)['status']);
        if ($enrollment->fresh()->status !== EnrollmentStatus::Completed) {
            app(WorkflowAdvancer::class)->advance($enrollment->fresh());
        }

        $this->assertSame(1, $core->count(), 'Exactly one send.');
        $this->assertSame('Hi Dana, see you soon.', $core->lastPayload()['message']);
        $this->assertSame(EnrollmentStatus::Completed, $enrollment->fresh()->status);
        $this->assertSame(1, DB::table('contact_tasks')->where('enrollment_id', $enrollment->id)->count(), 'Still exactly one task.');
        $this->assertSame('done', DB::table('contact_tasks')->where('enrollment_id', $enrollment->id)->value('status'));

        // A second resume / replayed advance cannot send again.
        $this->assertSame('not_waiting', $waits->recheck($business, $enrollment->id)['status']);
        app(WorkflowAdvancer::class)->advance($enrollment->fresh());
        $this->assertSame(1, $core->count());
    }

    public function test_advancing_a_parked_enrollment_again_does_not_duplicate_the_task_or_send(): void
    {
        $business = $this->tenant();
        $snippet = $this->snip($business, 'Hi {{contact_first_name}}');
        $core = $this->captureSendCore(0);

        [$enrollment] = $this->runStep($business, ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '1']);
        app(WorkflowAdvancer::class)->advance($enrollment->fresh());
        app(WorkflowAdvancer::class)->advance($enrollment->fresh());

        $this->assertSame(0, $core->count());
        $this->assertSame(1, DB::table('contact_tasks')->where('enrollment_id', $enrollment->id)->count());
    }

    public function test_first_name_fallback_applies_only_where_configured(): void
    {
        $business = $this->tenant();
        $core = $this->captureSendCore(1);

        [$enrollment] = $this->runStep($business, ['source' => 'write', 'body' => 'Hi {{contact_first_name}}', 'first_name_fallback' => 'there']);

        $this->assertSame('Hi there', $core->lastPayload()['message']);
        $this->assertSame(EnrollmentStatus::Completed, $enrollment->status);
    }

    public function test_a_step_cannot_deliver_an_unknown_token_even_in_write_mode(): void
    {
        $business = $this->tenant();
        $core = $this->captureSendCore(0);

        [$enrollment] = $this->runStep($business, ['source' => 'write', 'body' => 'Hi {{no_such_variable}}']);

        $this->assertSame(0, $core->count());
        $this->assertNotSame(EnrollmentStatus::Completed, $enrollment->status);
    }

    public function test_the_sms_dispatcher_itself_refuses_a_message_holding_a_token(): void
    {
        $business = $this->tenant();
        $core = $this->captureSendCore(1);
        [$enrollment, $contact] = $this->runStep($business, ['source' => 'write', 'body' => 'First run ok']);

        $node = \App\Models\AutomationWorkflowNode::query()->where('node_type', 'send_sms')->firstOrFail();
        $outcome = app(\App\Library\Automation\Workflow\Runtime\AutomationSmsDispatcher::class)
            ->send($node, $enrollment, $business, $contact, 'Hello {{deposit_amount}}');

        $this->assertSame('unresolved_variable', $outcome->safeErrorSummary);
        $this->assertCount(0, array_filter($core->payloads, fn ($p) => str_contains($p['message'], '{{')), 'No token ever reached the send core.');
    }
}
