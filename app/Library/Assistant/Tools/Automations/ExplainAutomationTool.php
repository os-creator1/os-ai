<?php

namespace App\Library\Assistant\Tools\Automations;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Redactor;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Automation\Workflow\WorkflowDefinitionValidator;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use Illuminate\Support\Str;

/** What an existing automation does, step by step, and what looks wrong with it. Read only. */
final class ExplainAutomationTool extends BaseRead
{
    protected const KEY = 'explain_automation';

    protected const TITLE = 'Explain an automation';

    protected const MODULE = 'automations';

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    public function __construct(private readonly WorkflowDefinitionValidator $validator)
    {
    }

    public function description(): string
    {
        return 'Explain an existing automation and find logical problems in it. args: name (optional; omit to list automations).';
    }

    public function rules(): array
    {
        return ['name' => ['nullable', 'string', 'max:120']];
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $query = AutomationWorkflow::query()->where('business_id', $context->business->id);
        app(\App\Library\Automation\Workflow\WorkflowLocationAuthority::class)->restrictListing($query, (int) $context->user->id, $context->business);
        $name = mb_strtolower(trim((string) ($args['name'] ?? '')));
        $workflow = $name === '' ? null : (clone $query)->whereRaw('LOWER(name) LIKE ?', ['%' . addcslashes($name, '%_\\') . '%'])->orderByDesc('id')->first();
        $all = $query->orderByDesc('id')->limit(30)->get();

        if ($workflow === null) {
            return new ToolResult($this->key(), ['automations' => $all->map(fn ($w): array => ['name' => (string) $w->name, 'status' => $w->status instanceof \BackedEnum ? $w->status->value : (string) $w->status])->all()], [['label' => 'Automations', 'value' => (string) $all->count()]], [], $name === '' ? [] : ['No automation matched that name.']);
        }

        $version = AutomationWorkflowVersion::query()->where('workflow_id', $workflow->id)->orderByDesc('version_number')->first();
        $definition = $version?->definition ?? [];
        $root = $definition['root'] ?? [];
        $steps = [];
        $problems = [];
        $this->walk($root['next'] ?? [], '', $steps, $problems, false);

        foreach ($this->validator->validate($definition) as $messages) {
            $problems = [...$problems, ...$messages];
        }

        if (($root['next'] ?? []) === []) {
            $problems[] = 'It starts but has no steps, so it does nothing.';
        }

        $url = $this->url($context, 'customer.workspaces.businesses.automations.workflows.show', [$workflow->uid]);

        return new ToolResult(
            $this->key(),
            ['name' => (string) $workflow->name, 'trigger' => $root['config']['trigger_type'] ?? null, 'status' => $workflow->status instanceof \BackedEnum ? $workflow->status->value : (string) $workflow->status, 'steps' => array_slice($steps, 0, 25), 'problems' => array_slice(array_values(array_unique($problems)), 0, 8)],
            [['label' => 'Steps', 'value' => (string) count($steps)], ['label' => 'Problems found', 'value' => (string) count(array_unique($problems))]],
            $url === null ? [] : [['label' => 'Open in builder', 'url' => $url]],
            blocks: [Blocks::workflow(array_map(fn (string $s): array => ['kind' => 'Step', 'label' => $s], $steps), (string) $workflow->name, $url)],
        );
    }

    private function walk(array $nodes, string $prefix, array &$steps, array &$problems, bool $sentSinceWait): bool
    {
        foreach ($nodes as $node) {
            $type = (string) ($node['type'] ?? '');
            $config = $node['config'] ?? [];
            $detail = match ($type) {
                'wait' => isset($config['amount']) ? ' ' . $config['amount'] . ' ' . $config['unit'] : '',
                'send_sms' => ': ' . Str::limit(Redactor::text((string) ($config['body'] ?? 'saved snippet')), 100),
                'send_email' => ': ' . Str::limit(Redactor::text((string) ($config['subject'] ?? 'saved snippet')), 100),
                default => '',
            };
            $steps[] = $prefix . str_replace('_', ' ', $type) . $detail;
            $sends = in_array($type, ['send_sms', 'send_email'], true);

            if ($sends && $sentSinceWait) {
                $problems[] = 'Two messages are sent back to back with no wait between them.';
            }

            $sentSinceWait = $type === 'wait' ? false : ($sentSinceWait || $sends);

            // Each branch starts from here; what follows a step continues its own line.
            $afterLanes = $sentSinceWait;

            foreach (['yes', 'no'] as $lane) {
                if (! empty($node[$lane])) {
                    $afterLanes = $this->walk($node[$lane], $prefix . $lane . ': ', $steps, $problems, $sentSinceWait) || $afterLanes;
                }
            }

            $sentSinceWait = empty($node['next']) ? $afterLanes : $this->walk($node['next'], $prefix, $steps, $problems, $afterLanes);
        }

        return $sentSinceWait;
    }
}
