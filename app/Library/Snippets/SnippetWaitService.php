<?php

namespace App\Library\Snippets;

use App\Enums\Automation\Workflow\EnrollmentStatus;
use App\Enums\Automation\Workflow\StepRunStatus;
use App\Jobs\Automation\Workflow\AdvanceWorkflowEnrollment;
use App\Library\Automation\Workflow\Contracts\NodeExecutionOutcome;
use App\Library\Tasks\ContactTaskManager;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepRun;
use App\Models\AutomationWorkflowNode;
use App\Models\Business;
use App\Models\Contacts;
use Illuminate\Support\Facades\DB;

/**
 * A snippet step that cannot be filled in for one contact WAITS for that
 * contact instead of sending something half-filled.
 *
 * park()    the step run goes `waiting` (reason `missing_values`, with what is
 *           missing) and the journey is held at that same step; ONE task is
 *           raised, linked to the contact and the run (ContactTaskManager is
 *           idempotent per run + step, so a retry never raises a second).
 * recheck() the focused "resume" action: re-render the held step now and, only
 *           if everything resolves, wake the journey. The advancer then
 *           re-claims the SAME step run (one conditional update, one winner),
 *           re-renders, and sends once. Still-missing values leave it waiting.
 *
 * Nothing here sends.
 */
class SnippetWaitService
{
    public const WAIT_REASON = 'missing_values';

    public const TASK_KIND = 'fill_values';

    public function __construct(private readonly ContactTaskManager $tasks)
    {
    }

    /** @param list<array{token: string, label: string, reason: string}> $missing */
    public function park(AutomationWorkflowNode $node, AutomationEnrollment $enrollment, Business $business, Contacts $contact, string $channel, string $label, array $missing): NodeExecutionOutcome
    {
        $names = implode(', ', array_map(fn (array $m): string => strtolower($m['label']), $missing));
        $channelName = $channel === 'email' ? 'email' : 'text';
        $title = sprintf('Add %s for %s, then resume the %s', $names, $this->contactName($contact), $channelName);

        $task = $this->tasks->createForStep(
            $business,
            $contact,
            (int) $enrollment->getKey(),
            (int) $node->getKey(),
            $title,
            null,
            $enrollment->business_location_id === null ? null : (int) $enrollment->business_location_id,
            self::TASK_KIND,
        );

        if (! $task['created']) {
            // A replay or a second wait on the same step: the one task stays, reopened if it had been closed, and says what is missing NOW.
            DB::table('contact_tasks')->where('id', $task['id'])->where('business_id', (int) $business->id)
                ->update(['title' => mb_substr($title, 0, 255), 'status' => 'open', 'completed_at' => null, 'completed_by_user_id' => null, 'updated_at' => now()]);
        }

        return NodeExecutionOutcome::waitForValues(self::WAIT_REASON, [
            'message' => sprintf('%s is missing: %s', ucfirst($label), $names),
            'missing' => $missing,
            'task_id' => $task['id'],
            'channel' => $channel,
        ]);
    }

    /** The step now resolves: the task, if any, is done. */
    public function resolved(Business $business, AutomationEnrollment $enrollment, AutomationWorkflowNode $node): void
    {
        DB::table('contact_tasks')
            ->where('business_id', (int) $business->id)
            ->where('enrollment_id', (int) $enrollment->getKey())
            ->where('node_id', (int) $node->getKey())
            ->where('kind', self::TASK_KIND)
            ->where('status', 'open')
            ->update(['status' => 'done', 'completed_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @return array{status: string, missing?: list<array{token: string, label: string, reason: string}>, problem?: string}
     *         status: not_found | not_waiting | still_missing | problem | resumed
     */
    public function recheck(Business $business, int $enrollmentId, ?int $expectedNodeId = null, ?int $taskId = null): array
    {
        $enrollment = AutomationEnrollment::query()->where('business_id', (int) $business->id)->whereKey($enrollmentId)->first();

        if ($enrollment === null) {
            return ['status' => 'not_found'];
        }

        // A task-driven recheck is only for the step THAT task was raised for: the enrollment must still be waiting at
        // that node, on that node's waiting run, and the task itself must still be this Business's open fill-values task.
        if ($taskId !== null) {
            $open = DB::table('contact_tasks')
                ->where('id', $taskId)->where('business_id', (int) $business->id)
                ->where('enrollment_id', (int) $enrollment->getKey())->where('node_id', $expectedNodeId)
                ->where('kind', self::TASK_KIND)->where('status', 'open')->exists();

            if (! $open) {
                return ['status' => 'not_waiting'];
            }
        }

        if ($expectedNodeId !== null && (int) $enrollment->current_node_id !== $expectedNodeId) {
            return ['status' => 'not_waiting'];
        }

        $run = $this->waitingRun($enrollment);

        if ($run === null || $enrollment->status !== EnrollmentStatus::Waiting || $enrollment->resume_at !== null
            || ($expectedNodeId !== null && (int) $run->node_id !== $expectedNodeId)) {
            return ['status' => 'not_waiting'];
        }

        $node = AutomationWorkflowNode::query()->whereKey((int) $run->node_id)->where('business_id', (int) $business->id)->first();
        $contact = Contacts::query()->where('business_id', (int) $business->id)->whereKey((int) $enrollment->contact_id)->first();

        if ($node === null || $contact === null) {
            return ['status' => 'not_waiting'];
        }

        $channel = $node->node_type->value === 'send_email' ? 'email' : 'sms';
        $result = app(SnippetStepRunner::class)->inspect(is_array($node->config) ? $node->config : [], $enrollment, $business, $contact, $channel);

        if ($result['problem'] !== null) {
            return ['status' => 'problem', 'problem' => SnippetStepContent::describe($result['problem'])];
        }

        if ($result['missing'] !== [] || $result['unknown'] !== []) {
            $detail = (array) json_decode((string) $run->wait_detail, true);
            $detail['missing'] = $result['missing'];
            AutomationStepRun::query()->whereKey($run->getKey())->update(['wait_detail' => json_encode($detail), 'updated_at' => now()]);

            return ['status' => 'still_missing', 'missing' => $result['missing']];
        }

        // ONE winner: only the call that flips Waiting -> Active dispatches.
        $woken = AutomationEnrollment::query()
            ->whereKey($enrollment->getKey())
            ->where('status', EnrollmentStatus::Waiting->value)
            ->whereNull('resume_at')
            ->where('current_node_id', (int) $run->node_id)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from((new AutomationStepRun())->getTable())
                ->where('id', (int) $run->getKey())->where('enrollment_id', (int) $enrollment->getKey())
                ->where('node_id', (int) $run->node_id)->where('status', 'waiting')->where('wait_reason', 'missing_values'))
            ->update(['status' => EnrollmentStatus::Active->value, 'last_advanced_at' => now(), 'updated_at' => now()]);

        // A lost race (repeat click, a concurrent wake, the step moved on) is NOT "resumed" and queues nothing.
        if ($woken !== 1) {
            return ['status' => 'not_waiting'];
        }

        AdvanceWorkflowEnrollment::dispatch((int) $enrollment->getKey());

        return ['status' => 'resumed'];
    }

    /** The waiting-for-values step run a task belongs to, scoped to the Business. */
    public function enrollmentForTask(Business $business, object $task): ?AutomationEnrollment
    {
        if ($task->enrollment_id === null || ($task->kind ?? null) !== self::TASK_KIND) {
            return null;
        }

        return AutomationEnrollment::query()->where('business_id', (int) $business->id)->whereKey((int) $task->enrollment_id)->first();
    }

    private function waitingRun(AutomationEnrollment $enrollment): ?AutomationStepRun
    {
        return AutomationStepRun::query()
            ->where('enrollment_id', $enrollment->getKey())
            ->where('node_id', $enrollment->current_node_id)
            ->where('status', StepRunStatus::Waiting->value)
            ->where('wait_reason', self::WAIT_REASON)
            ->first();
    }

    private function contactName(Contacts $contact): string
    {
        $name = DB::table('contacts_custom_field as v')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->where('v.contact_id', (int) $contact->id)
            ->whereIn('f.tag', ['FIRST_NAME', 'LAST_NAME'])
            ->orderBy('f.tag')
            ->pluck('v.value', 'f.tag');

        $full = trim(($name['FIRST_NAME'] ?? '') . ' ' . ($name['LAST_NAME'] ?? ''));

        return $full !== '' ? $full : (string) $contact->phone;
    }
}
