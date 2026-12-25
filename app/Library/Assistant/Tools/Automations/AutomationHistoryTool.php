<?php

namespace App\Library\Assistant\Tools\Automations;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Timeline\Sources\AutomationActivitySource;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepRun;

/** What an automation has done, and for one contact, why it did or did not run. Facts from the records only. */
final class AutomationHistoryTool extends BaseRead
{
    use WorkflowSteps;

    protected const KEY = 'automation_history';

    protected const TITLE = 'Automation history';

    protected const MODULE = 'automations';

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    public function description(): string
    {
        return 'Run history of one automation. args: name, contact (optional: name, phone or handle, to explain why it did or did not run for that person).';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:120'], 'contact' => ['nullable', 'string', 'max:80']];
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $workflow = $this->workflowNamed($context, (string) $args['name']);
        $version = $this->latestVersion($workflow);
        $status = $workflow->status instanceof \BackedEnum ? $workflow->status->value : (string) $workflow->status;
        $base = AutomationEnrollment::query()->where('business_id', $context->business->id)->where('workflow_id', $workflow->id);
        $url = $this->url($context, 'customer.workspaces.businesses.automations.workflows.show', [$workflow->uid]);
        $links = $url === null ? [] : [['label' => 'Open automation', 'url' => $url]];
        $reasons = [];

        if ($workflow->published_version_id === null) {
            $reasons[] = 'It has never been published, so it has never run.';
        } elseif ($status !== 'published') {
            $reasons[] = "It is {$status} at the moment, so nobody new enters it.";
        }

        if (empty($args['contact'])) {
            $counts = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
            $failed = AutomationStepRun::query()->where('business_id', $context->business->id)->whereIn('enrollment_id', (clone $base)->select('id'))
                ->where('status', 'failed')->orderByDesc('id')->limit(5)->get(['node_type', 'safe_error_summary'])
                ->map(fn ($s): array => ['step' => (string) ($s->node_type instanceof \BackedEnum ? $s->node_type->value : $s->node_type), 'problem' => (string) $s->safe_error_summary])->all();

            return new ToolResult($this->key(), ['status' => $status, 'runs' => $counts, 'recent_failures' => $failed, 'notes' => $reasons],
                [['label' => 'People entered', 'value' => (string) array_sum($counts)], ['label' => 'Recent failed steps', 'value' => (string) count($failed)]], $links, $reasons,
                blocks: Blocks::list(Blocks::table(['Result', 'People'], array_map(fn ($k, $v): array => [ucfirst((string) $k), (int) $v], array_keys($counts), $counts), (string) $workflow->name)));
        }

        $contact = $this->contactOrRefuse($context, $this->oneContact($context, (string) $args['contact'])['uid']);
        $enrollment = (clone $base)->where('contact_id', $contact->id)->orderByDesc('id')->first();

        if ($enrollment === null) {
            $trigger = (string) ($version?->definition['root']['config']['trigger_type'] ?? '');

            if ($trigger === 'contact_created' && $version?->published_at !== null && $contact->created_at->lt($version->published_at)) {
                $reasons[] = 'The contact was added before the current version was published.';
            }

            $reasons[] = 'This contact never entered it. It starts when: ' . str_replace('_', ' ', $trigger ?: 'its trigger happens') . '.';

            return new ToolResult($this->key(), ['entered' => false, 'status' => $status, 'reasons' => $reasons], [['label' => 'Entered', 'value' => 'No']], $links, $reasons);
        }

        $steps = AutomationStepRun::query()->where('business_id', $context->business->id)->where('enrollment_id', $enrollment->id)->orderBy('id')->limit(25)->get()
            ->map(fn ($s): array => ['step' => (string) ($s->node_type instanceof \BackedEnum ? $s->node_type->value : $s->node_type), 'result' => (string) ($s->status instanceof \BackedEnum ? $s->status->value : $s->status), 'note' => (string) ($s->safe_error_summary ?: $s->safe_result_summary)])->all();
        $state = (string) ($enrollment->status instanceof \BackedEnum ? $enrollment->status->value : $enrollment->status);
        $exit = AutomationActivitySource::reason($enrollment->exit_reason);

        return new ToolResult($this->key(), ['entered' => true, 'run_status' => $state, 'ended_because' => $exit, 'waiting_until' => $enrollment->resume_at?->toIso8601String(), 'steps' => $steps, 'notes' => $reasons],
            array_values(array_filter([['label' => 'Run', 'value' => ucfirst($state)], $exit ? ['label' => 'Ended because', 'value' => $exit] : null])), $links, $reasons,
            blocks: Blocks::list(Blocks::table(['Step', 'Result', 'Note'], array_map(fn (array $s): array => [str_replace('_', ' ', $s['step']), $s['result'], $s['note']], $steps), 'This contact')));
    }
}
