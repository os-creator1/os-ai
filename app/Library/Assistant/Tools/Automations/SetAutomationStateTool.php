<?php

namespace App\Library\Assistant\Tools\Automations;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Automation\Workflow\Runtime\WorkflowLifecycleService;
use App\Library\Automation\Workflow\WorkflowLocationAuthority;
use App\Library\Automation\Workflow\WorkflowPublisher;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;

/** Turn an automation on (publish or resume) or pause it, through the same services as the builder. */
final class SetAutomationStateTool extends BaseAction
{
    use WorkflowSteps;

    protected const KEY = 'set_automation_state';

    protected const TITLE = 'Turn an automation on or off';

    protected const MODULE = 'automations';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    public function __construct(private readonly WorkflowPublisher $publisher, private readonly WorkflowLifecycleService $lifecycle)
    {
    }

    public function description(): string
    {
        return 'Turn an automation ON or PAUSE it. args: name, state (on|paused).';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:120'], 'state' => ['required', 'in:on,paused']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $name = mb_strtolower(trim((string) $args['name']));
        $query = fn () => $this->operable($context)->orderByDesc('id')->limit(8);
        $matches = $query()->whereRaw('LOWER(name) = ?', [$name])->get();
        $matches = $matches->isNotEmpty() ? $matches : $query()->whereRaw('LOWER(name) LIKE ?', ['%' . addcslashes($name, '%_\\') . '%'])->get();
        $all = $matches->isNotEmpty() ? $matches : $query()->get();

        if ($matches->count() !== 1) {
            throw new AssistantMissingInformation(['Which automation?'], ($matches->isEmpty() ? $all : $matches)->pluck('name')->take(8)->values()->all());
        }

        $workflow = $matches->first();
        $status = $this->status($workflow);
        $on = $args['state'] === 'on';

        if ($status === 'archived') {
            throw new AssistantActionRefused('archived', 'That automation is archived.');
        }

        if (($on && $status === 'published') || (! $on && $status !== 'published')) {
            throw new AssistantActionRefused('already', $on ? 'That automation is already on.' : 'That automation is not on.');
        }

        $lines = [$this->line('Automation', (string) $workflow->name), $this->line('Now', $status === 'published' ? 'On' : ucfirst($status)), $this->line('After', $on ? 'On' : 'Paused')];
        $effects = [$on ? 'From now on it runs by itself and may message your contacts.' : 'No further steps run until you turn it back on.'];

        if ($on) {
            // Resuming runs what was published; a first turn-on publishes the draft. Show exactly that version.
            $latest = $this->latestVersion($workflow);
            $runs = $status === 'paused' ? AutomationWorkflowVersion::query()->find($workflow->published_version_id) : $latest;
            $lines[] = $this->line('Steps that will run', implode("\n", $this->outline((array) $runs?->definition)) ?: '(no steps)');

            if ($runs !== null && $latest !== null && $latest->id !== $runs->id) {
                $effects[] = 'UNPUBLISHED CHANGES ARE NOT INCLUDED: the saved draft stays a draft. Publish it in the automation builder to use it.';
            }
        }

        return new ActionPreview(
            title: $on ? 'Turn automation on' : 'Pause automation',
            lines: $lines,
            effects: $effects,
            recipients: [],
            cost: null,
            resolved: ['workflow_uid' => (string) $workflow->uid, 'state' => $args['state']],
            confirmLabel: $on ? 'Turn on' : 'Pause',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $workflow = $this->workflow($context, (string) $resolved['workflow_uid']);
        $latest = AutomationWorkflowVersion::query()->where('workflow_id', $workflow->id)->orderByDesc('version_number')->first();

        return [$this->status($workflow), $latest?->version_number, $latest?->definition];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $workflow = $this->workflow($context, (string) $resolved['workflow_uid']);

        try {
            if ($resolved['state'] === 'paused') {
                $this->lifecycle->pause($workflow);
            } elseif ($this->status($workflow) === 'paused') {
                $this->lifecycle->resume($workflow);
            } else {
                $this->publisher->publish($workflow, (int) $context->user->id);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new AssistantActionRefused('workflow_refused', (string) collect($e->errors())->flatten()->first());
        }

        return new ActionOutcome($resolved['state'] === 'on' ? 'The automation is on.' : 'The automation is paused.', $this->url($context, 'customer.workspaces.businesses.automations.workflows.show', [$workflow->uid]));
    }

    private function workflow(AssistantContext $context, string $uid): AutomationWorkflow
    {
        return $this->operable($context)->where('uid', $uid)->first()
            ?? throw new AssistantActionRefused('workflow_gone', 'That automation is no longer available to you, so nothing was changed.');
    }

    /** The automations page's own Location rule: a Business-wide workflow needs reach of every Location. */
    private function operable(AssistantContext $context): \Illuminate\Database\Eloquent\Builder
    {
        $query = AutomationWorkflow::query()->where('business_id', $context->business->id);
        app(WorkflowLocationAuthority::class)->restrictListing($query, (int) $context->user->id, $context->business);

        return $query;
    }

    private function status(AutomationWorkflow $workflow): string
    {
        return $workflow->status instanceof \BackedEnum ? $workflow->status->value : (string) $workflow->status;
    }
}
