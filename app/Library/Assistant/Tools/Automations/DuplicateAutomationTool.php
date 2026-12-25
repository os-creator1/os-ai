<?php

namespace App\Library\Assistant\Tools\Automations;

use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Automation\Workflow\WorkflowDraftService;
use App\Library\Automation\Workflow\WorkflowLocationAuthority;
use App\Models\AutomationWorkflow;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A switched-off copy of an automation, to change safely. */
final class DuplicateAutomationTool extends BaseAction
{
    use WorkflowSteps;

    protected const KEY = 'duplicate_automation';

    protected const TITLE = 'Duplicate an automation';

    protected const MODULE = 'automations';

    protected const RISK = Risk::Low;

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    public function __construct(private readonly WorkflowDraftService $drafts)
    {
    }

    public function description(): string
    {
        return 'Copy an automation as a new draft that is switched off. args: name, new_name (optional).';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:120'], 'new_name' => ['nullable', 'string', 'min:2', 'max:120']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $workflow = $this->workflowNamed($context, (string) $args['name']);
        $version = $this->latestVersion($workflow) ?? throw new AssistantActionRefused('no_steps', 'That automation has nothing to copy yet.');
        $name = trim((string) ($args['new_name'] ?? '')) ?: Str::limit($workflow->name, 110, '') . ' (copy)';

        if (AutomationWorkflow::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new AssistantActionRefused('duplicate_name', "You already have an automation called \"{$name}\".");
        }

        return new ActionPreview(
            title: 'Duplicate automation',
            lines: [$this->line('Copy of', (string) $workflow->name), $this->line('New name', $name), $this->line('Steps', implode("\n", $this->outline((array) $version->definition)) ?: '(no steps)')],
            effects: ['The copy is a draft and stays switched off until you publish it.'],
            recipients: [],
            cost: null,
            resolved: ['version_id' => (int) $version->id, 'workflow_uid' => (string) $workflow->uid, 'name' => $name],
            confirmLabel: 'Create copy',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return [(int) $this->source($context, $resolved)->definition_revision, AutomationWorkflow::query()->where('business_id', $context->business->id)->where('name', $resolved['name'])->exists()];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $definition = (array) $this->source($context, $resolved)->definition;

        try {
            app(WorkflowLocationAuthority::class)->assertMayDraft((int) $context->user->id, $context->business, $definition);
        } catch (ValidationException $e) {
            throw new AssistantActionRefused('location', (string) collect($e->errors())->flatten()->first());
        }

        $trigger = WorkflowTriggerType::from((string) ($definition['root']['config']['trigger_type'] ?? 'contact_created'));
        $copy = $this->drafts->createWorkflowWithDraft($context->business, $resolved['name'], $trigger, (int) $context->user->id);
        $draft = $this->drafts->ensureDraft($copy);
        $this->drafts->autosave($draft, $this->rekeyed($definition), (int) $draft->definition_revision);

        return new ActionOutcome("\"{$copy->name}\" was created. It is not active.", $this->url($context, 'customer.workspaces.businesses.automations.workflows.show', [$copy->uid]));
    }

    private function source(AssistantContext $context, array $resolved): \App\Models\AutomationWorkflowVersion
    {
        $workflow = $this->workflows($context)->where('uid', $resolved['workflow_uid'])->first();
        $version = $workflow === null ? null : $this->latestVersion($workflow);

        if ($version === null || (int) $version->id !== (int) $resolved['version_id']) {
            throw new AssistantActionRefused('automation_changed', 'That automation changed, so nothing was copied.');
        }

        return $version;
    }

    /** Step keys identify steps inside one workflow; the copy gets its own. */
    private function rekeyed(array $definition): array
    {
        $walk = function (array $nodes) use (&$walk): array {
            return array_map(function (array $node) use (&$walk): array {
                $node['key'] = (string) Str::uuid();

                foreach (['yes', 'no', 'next'] as $lane) {
                    if (isset($node[$lane])) {
                        $node[$lane] = $walk($node[$lane]);
                    }
                }

                return $node;
            }, $nodes);
        };
        $definition['root']['next'] = $walk((array) ($definition['root']['next'] ?? []));

        return $definition;
    }
}
