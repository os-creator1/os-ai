<?php

namespace App\Library\Assistant\Tools\Automations;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Blocks\DraftsContent;
use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Automation\Workflow\WorkflowDefinitionValidator;
use App\Library\Automation\Workflow\WorkflowDraftService;
use App\Models\AutomationWorkflow;
use App\Models\Tag;
use Illuminate\Support\Str;

/**
 * Turns a plain description of steps into a DRAFT the customer opens in the existing builder. It is never published:
 * nothing runs until the customer reviews it there and switches it on.
 */
final class BuildAutomationTool extends BaseAction implements DraftsContent
{
    protected const KEY = 'build_automation';

    protected const TITLE = 'Build a draft automation';

    protected const MODULE = 'automations';

    protected const RISK = Risk::Low;

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    private const MAX_STEPS = 15;

    public function __construct(private readonly WorkflowDraftService $drafts, private readonly WorkflowDefinitionValidator $validator)
    {
    }

    public function description(): string
    {
        $triggers = implode(', ', array_map(fn (WorkflowTriggerType $t): string => $t->value, self::triggers()));

        return 'Build a DRAFT automation with steps. args: name, trigger (' . $triggers . '), steps = list of {type: wait|send_sms|send_email|add_tag|remove_tag|notify_team|if_replied|if_has_tag, minutes|hours|days (wait), message (send_sms, send_email, notify_team), subject (send_email), tag (tag steps), yes: [steps], no: [steps] (if_ steps)}.';
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'trigger' => ['required', 'string', 'in:' . implode(',', array_map(fn (WorkflowTriggerType $t): string => $t->value, self::triggers()))],
            'steps' => ['required', 'array', 'min:1', 'max:' . self::MAX_STEPS],
        ];
    }

    public function blocks(array $args): array
    {
        return [Blocks::workflow(array_map(fn ($step): array => [
            'kind' => ucfirst(str_replace('_', ' ', (string) ($step['type'] ?? 'step'))),
            'label' => (string) ($step['message'] ?? $step['subject'] ?? (isset($step['days']) ? $step['days'] . ' day(s)' : (isset($step['hours']) ? $step['hours'] . ' hour(s)' : ''))),
        ], array_values(array_filter((array) $args['steps'], 'is_array'))), (string) $args['name'])];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $name = trim((string) $args['name']);
        $trigger = WorkflowTriggerType::from((string) $args['trigger']);

        if ($this->nameTaken($context, $name)) {
            throw new AssistantActionRefused('duplicate_name', "You already have an automation called \"{$name}\". Choose a different name.");
        }

        $steps = $this->clean($context, $args['steps'], 0, $count);
        $definition = $this->workflowDefinition($context, $trigger, $steps);
        $problems = array_values(array_unique(array_merge(...array_values($this->validator->validate($definition)) ?: [[]])));
        $lines = [$this->line('Name', $name), $this->line('Starts when', $trigger->label())];

        foreach ($this->describe($steps) as $index => $sentence) {
            $lines[] = $this->line('Step ' . ($index + 1), $sentence);
        }

        return new ActionPreview(
            title: 'Build a draft automation',
            lines: $lines,
            effects: array_values(array_merge(
                ['A draft is created for you to edit in the automation builder. It stays switched off until you publish it.', 'Nothing is sent to anyone now.'],
                array_map(fn (string $p): string => 'Needs attention before publishing: ' . $p, array_slice($problems, 0, 5)),
            )),
            recipients: [],
            cost: null,
            resolved: ['name' => $name, 'trigger' => $trigger->value, 'steps' => $steps],
            confirmLabel: 'Create draft',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return ['taken' => $this->nameTaken($context, (string) $resolved['name']), 'tags' => Tag::query()->where('business_id', $context->business->id)->whereNull('archived_at')->whereIn('id', $this->tagIds($resolved['steps']))->pluck('id')->sort()->values()->all()];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        if ($this->nameTaken($context, (string) $resolved['name'])) {
            throw new AssistantActionRefused('duplicate_name', 'An automation with that name now exists.');
        }

        $trigger = WorkflowTriggerType::from((string) $resolved['trigger']);
        $workflow = $this->drafts->createWorkflowWithDraft($context->business, (string) $resolved['name'], $trigger, (int) $context->user->id);
        $draft = $this->drafts->ensureDraft($workflow);
        $this->drafts->autosave($draft, $this->workflowDefinition($context, $trigger, $resolved['steps']), (int) $draft->definition_revision);

        return new ActionOutcome(
            "Draft automation \"{$workflow->name}\" was created. It is not active.",
            $this->url($context, 'customer.workspaces.businesses.automations.workflows.show', [$workflow->uid]),
            ['workflow_uid' => (string) $workflow->uid],
        );
    }

    /** Validates model-offered steps into a closed shape; unknown types or missing values become a question. */
    private function clean(AssistantContext $context, mixed $steps, int $depth, ?int &$count): array
    {
        $count ??= 0;
        $out = [];

        if (! is_array($steps) || $depth > 2) {
            throw new AssistantMissingInformation(['That is nested too deeply. Can you describe fewer branches?']);
        }

        foreach (array_values($steps) as $raw) {
            if (++$count > self::MAX_STEPS || ! is_array($raw)) {
                throw new AssistantMissingInformation(['That is too many steps for one draft. Which are the most important?']);
            }

            $type = (string) ($raw['type'] ?? '');
            $step = ['type' => $type];
            $text = trim((string) ($raw['message'] ?? ''));

            switch ($type) {
                case 'wait':
                    foreach (['minutes', 'hours', 'days'] as $unit) {
                        if (isset($raw[$unit]) && (int) $raw[$unit] > 0) {
                            $step += ['amount' => (int) $raw[$unit], 'unit' => $unit];
                            break;
                        }
                    }

                    if (! isset($step['amount'])) {
                        throw new AssistantMissingInformation(['How long should it wait?']);
                    }

                    break;

                case 'send_sms':
                case 'notify_team':
                case 'send_email':
                    if ($text === '') {
                        throw new AssistantMissingInformation(['What should that message say?']);
                    }

                    $step['message'] = Str::limit($text, $type === 'notify_team' ? 250 : 1500, '');

                    if ($type === 'send_email') {
                        $step['subject'] = Str::limit(trim((string) ($raw['subject'] ?? '')), 190, '') ?: 'A message from ' . $context->business->name;
                    }

                    break;

                case 'add_tag':
                case 'remove_tag':
                case 'if_has_tag':
                    $tag = Tag::query()->where('business_id', $context->business->id)->whereNull('archived_at')->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) ($raw['tag'] ?? '')))])->first()
                        ?? throw new AssistantMissingInformation(['Which existing tag should that step use?'], Tag::query()->where('business_id', $context->business->id)->whereNull('archived_at')->limit(8)->pluck('name')->all());
                    $step += ['tag_id' => (int) $tag->id, 'tag' => (string) $tag->name];

                    break;

                case 'if_replied':
                    break;

                default:
                    throw new AssistantMissingInformation(["I can't build a step of type \"{$type}\" from chat. Add it in the builder, or choose a wait, text, email, tag, team note or if/else."]);
            }

            if (in_array($type, ['if_replied', 'if_has_tag'], true)) {
                $step['yes'] = $this->clean($context, $raw['yes'] ?? [], $depth + 1, $count);
                $step['no'] = $this->clean($context, $raw['no'] ?? [], $depth + 1, $count);
            }

            $out[] = $step;

            if (in_array($type, ['if_replied', 'if_has_tag'], true)) {
                break; // An If/Else ends its path; anything after it would be unreachable.
            }
        }

        return $out;
    }

    private function workflowDefinition(AssistantContext $context, WorkflowTriggerType $trigger, array $steps): array
    {
        $definition = $this->drafts->starterDefinition($trigger);
        $definition['root']['next'] = $this->nodes($steps);

        return $definition;
    }

    private function nodes(array $steps): array
    {
        return array_map(function (array $s): array {
            $node = ['key' => (string) Str::uuid()];

            return match ($s['type']) {
                'wait' => $node + ['type' => 'wait', 'config' => ['mode' => 'duration', 'amount' => $s['amount'], 'unit' => $s['unit']], 'next' => []],
                'send_sms' => $node + ['type' => 'send_sms', 'config' => ['body' => $s['message']], 'next' => []],
                'send_email' => $node + ['type' => 'send_email', 'config' => ['subject' => $s['subject'], 'body' => $s['message']], 'next' => []],
                'notify_team' => $node + ['type' => 'internal_notification', 'config' => ['message' => $s['message']], 'next' => []],
                'add_tag', 'remove_tag' => $node + ['type' => $s['type'], 'config' => ['tag_id' => $s['tag_id']], 'next' => []],
                'if_replied' => $node + ['type' => 'if_else', 'config' => ['match' => 'all', 'conditions' => [['subject' => 'contact.replied_since_enrollment', 'operator' => 'is_true']]], 'yes' => $this->nodes($s['yes']), 'no' => $this->nodes($s['no'])],
                'if_has_tag' => $node + ['type' => 'if_else', 'config' => ['match' => 'all', 'conditions' => [['subject' => 'contact.has_tag:' . $s['tag_id'], 'operator' => 'is_true']]], 'yes' => $this->nodes($s['yes']), 'no' => $this->nodes($s['no'])],
            };
        }, $steps);
    }

    /** @return array<int, string> */
    private function describe(array $steps, string $prefix = ''): array
    {
        $out = [];

        foreach ($steps as $s) {
            $out[] = $prefix . match ($s['type']) {
                'wait' => 'Wait ' . $s['amount'] . ' ' . ($s['amount'] === 1 ? rtrim($s['unit'], 's') : $s['unit']),
                'send_sms' => 'Send a text: "' . Str::limit($s['message'], 140) . '"',
                'send_email' => 'Send an email "' . $s['subject'] . '": "' . Str::limit($s['message'], 100) . '"',
                'notify_team' => 'Tell the team: "' . Str::limit($s['message'], 100) . '"',
                'add_tag' => 'Add the tag "' . $s['tag'] . '"',
                'remove_tag' => 'Remove the tag "' . $s['tag'] . '"',
                'if_replied' => 'If they replied…',
                'if_has_tag' => 'If they have the tag "' . $s['tag'] . '"…',
            };

            if (isset($s['yes'])) {
                $out = [...$out, ...$this->describe($s['yes'], $prefix . 'Yes → '), ...$this->describe($s['no'], $prefix . 'No → ')];
            }
        }

        return $out;
    }

    /** @return array<int, int> */
    private function tagIds(array $steps): array
    {
        $ids = [];

        foreach ($steps as $s) {
            $ids = [...$ids, ...(isset($s['tag_id']) ? [$s['tag_id']] : []), ...(isset($s['yes']) ? [...$this->tagIds($s['yes']), ...$this->tagIds($s['no'])] : [])];
        }

        return $ids;
    }

    private function nameTaken(AssistantContext $context, string $name): bool
    {
        return AutomationWorkflow::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists();
    }

    /** @return array<int, WorkflowTriggerType> */
    private static function triggers(): array
    {
        return array_values(array_filter(WorkflowTriggerType::cases(), fn (WorkflowTriggerType $t): bool => $t->isIngestableInThisSlice() && $t !== WorkflowTriggerType::ContactDateReached));
    }
}
