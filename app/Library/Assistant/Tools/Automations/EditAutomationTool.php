<?php

namespace App\Library\Assistant\Tools\Automations;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Automation\Workflow\WorkflowDefinitionValidator;
use App\Library\Automation\Workflow\WorkflowDraftService;
use App\Library\Automation\Workflow\WorkflowLocationAuthority;
use App\Models\Tag;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Changes to an existing automation's steps, written to its DRAFT only. The live version keeps running as it was until
 * the draft is published. Only the steps named are touched; everything else, including step kinds this cannot create,
 * is carried over unchanged.
 */
final class EditAutomationTool extends BaseAction
{
    use WorkflowSteps;

    protected const KEY = 'edit_automation';

    protected const TITLE = 'Edit an automation (draft)';

    protected const MODULE = 'automations';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    public function __construct(private readonly WorkflowDraftService $drafts, private readonly WorkflowDefinitionValidator $validator)
    {
    }

    public function description(): string
    {
        return 'Change steps of an existing automation (saved as a draft, not live). args: name, changes = list of: {op:set_wait, step?, minutes|hours|days}, {op:set_message, step?, message, subject?}, {op:remove, step}, {op:add, after (step number, 0=start), type: wait|send_sms|send_email|add_tag|remove_tag|notify_team, minutes|hours|days, message, subject, tag}, {op:add_condition, after, condition: replied|not_replied|has_tag, tag} (the steps after it then only run when it holds). Step numbers come from explain_automation.';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:120'], 'changes' => ['required', 'array', 'min:1', 'max:8']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $workflow = $this->workflowNamed($context, (string) $args['name']);
        $version = $this->latestVersion($workflow) ?? throw new AssistantActionRefused('no_steps', 'That automation has nothing to edit yet.');
        $before = (array) $version->definition;
        $after = $before;

        foreach (array_values($args['changes']) as $change) {
            $after['root']['next'] = $this->change($context, (array) ($after['root']['next'] ?? []), (array) $change);
        }

        $this->assertDraftable($context, $after);
        $problems = array_values(array_unique(array_merge(...array_values($this->validator->validate($after)) ?: [[]])));
        $lines = [$this->line('Automation', (string) $workflow->name)];

        foreach (['Before' => $before, 'After' => $after] as $label => $definition) {
            $lines[] = $this->line($label, implode("\n", $this->outline($definition)) ?: '(no steps)');
        }

        return new ActionPreview(
            title: 'Edit automation draft',
            lines: $lines,
            effects: array_values(array_merge(
                ['Only the draft changes. The running automation stays as it is until you publish the draft in the automation builder.'],
                array_map(fn (string $p): string => 'Needs attention before publishing: ' . $p, array_slice($problems, 0, 5)),
            )),
            recipients: [],
            cost: null,
            resolved: ['workflow_uid' => (string) $workflow->uid, 'definition' => $after],
            confirmLabel: 'Save draft',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $version = $this->latestVersion($this->workflow($context, $resolved));

        return [(int) $version?->id, (int) $version?->definition_revision];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $workflow = $this->workflow($context, $resolved);
        $this->assertDraftable($context, $resolved['definition']);
        $draft = $this->drafts->ensureDraft($workflow);
        $this->drafts->autosave($draft, $resolved['definition'], (int) $draft->definition_revision);

        return new ActionOutcome('The draft was saved. Publish it in the automation builder to make the change live.', $this->url($context, 'customer.workspaces.businesses.automations.workflows.show', [$workflow->uid]));
    }

    private function workflow(AssistantContext $context, array $resolved): \App\Models\AutomationWorkflow
    {
        return $this->workflows($context)->where('uid', $resolved['workflow_uid'])->first()
            ?? throw new AssistantActionRefused('automation_gone', 'That automation is no longer available, so nothing was changed.');
    }

    private function assertDraftable(AssistantContext $context, array $definition): void
    {
        try {
            app(WorkflowLocationAuthority::class)->assertMayDraft((int) $context->user->id, $context->business, $definition);
        } catch (ValidationException $e) {
            throw new AssistantActionRefused('location', (string) collect($e->errors())->flatten()->first());
        }
    }

    /** Apply one change to the step tree, addressing steps by their number in outline order. */
    private function change(AssistantContext $context, array $steps, array $change): array
    {
        $op = (string) ($change['op'] ?? '');
        $target = isset($change['step']) ? (int) $change['step'] : (isset($change['after']) ? (int) $change['after'] : null);

        if (in_array($op, ['set_wait', 'set_message'], true) && $target === null) {
            $target = $this->onlyStep($steps, $op === 'set_wait' ? ['wait'] : ['send_sms', 'send_email'], $op === 'set_wait' ? 'wait' : 'message');
        }

        if (! in_array($op, ['set_wait', 'set_message', 'remove', 'add', 'add_condition'], true) || $target === null) {
            throw new AssistantMissingInformation(['Which step should change, and how?']);
        }

        if ($target === 0) {
            return match ($op) {
                'add' => [$this->newNode($context, $change), ...$steps],
                'add_condition' => [$this->condition($context, $change, $steps)],
                default => throw new AssistantMissingInformation(['Which step number?']),
            };
        }

        $number = 0;
        $found = false;
        $walk = function (array $nodes) use (&$walk, &$number, &$found, $context, $change, $op, $target): array {
            $out = [];

            foreach (array_values($nodes) as $index => $node) {
                $hit = ++$number === $target;

                foreach (['yes', 'no', 'next'] as $lane) {
                    if (! empty($node[$lane])) {
                        $node[$lane] = $walk($node[$lane]);
                    }
                }

                if (! $hit) {
                    $out[] = $node;

                    continue;
                }

                $found = true;
                $rest = array_slice(array_values($nodes), $index + 1);

                if ($op === 'remove') {
                    if ($node['type'] === 'if_else') {
                        throw new AssistantActionRefused('branch', 'Removing a condition would drop its branches. Do that in the builder.');
                    }

                    return [...$out, ...($node['next'] ?? []), ...$walk($rest)];
                }

                if ($op === 'add' || $op === 'add_condition') {
                    if ($node['type'] === 'if_else') {
                        throw new AssistantActionRefused('branch', 'Steps cannot follow a condition. Add inside one of its branches instead.');
                    }

                    // The step's own continuation and its later siblings both come after the insertion point.
                    $following = [...($node['next'] ?? []), ...$rest];
                    $node['next'] = [];

                    return $op === 'add'
                        ? [...$out, $node, $this->newNode($context, $change), ...$following]
                        : [...$out, $node, $this->condition($context, $change, $following)];
                }

                $out[] = $this->updated($node, $op, $change);
            }

            return $out;
        };
        $result = $walk($steps);

        if (! $found) {
            throw new AssistantMissingInformation(["There is no step {$target}. Which step did you mean?"]);
        }

        return $result;
    }

    private function onlyStep(array $steps, array $types, string $word): int
    {
        $numbers = [];
        $n = 0;
        $walk = function (array $nodes) use (&$walk, &$numbers, &$n, $types): void {
            foreach ($nodes as $node) {
                if (in_array($node['type'], $types, true)) {
                    $numbers[] = $n + 1;
                }

                $n++;

                foreach (['yes', 'no', 'next'] as $lane) {
                    $walk($node[$lane] ?? []);
                }
            }
        };
        $walk($steps);

        if (count($numbers) !== 1) {
            throw new AssistantMissingInformation([$numbers === [] ? "That automation has no {$word} step." : "It has more than one {$word} step. Which step number?"]);
        }

        return $numbers[0];
    }

    private function updated(array $node, string $op, array $change): array
    {
        if ($op === 'set_wait') {
            if ($node['type'] !== 'wait') {
                throw new AssistantMissingInformation(['That step is not a wait. Which wait should change?']);
            }

            [$amount, $unit] = $this->duration($change);
            $node['config'] = ['mode' => 'duration', 'amount' => $amount, 'unit' => $unit];

            return $node;
        }

        $text = $this->text($change, 'message');
        $key = match ($node['type']) {
            'send_sms', 'send_email' => 'body',
            'internal_notification' => 'message',
            default => throw new AssistantMissingInformation(['That step has no message. Which message should change?']),
        };
        $node['config'][$key] = $text;

        // A step that used a saved snippet now says exactly this.
        unset($node['config']['snippet_uid'], $node['config']['snippet_id']);

        if ($node['type'] === 'send_email' && trim((string) ($change['subject'] ?? '')) !== '') {
            $node['config']['subject'] = Str::limit(trim((string) $change['subject']), 190, '');
        }

        return $node;
    }

    /** @return array{0: int, 1: string} */
    private function duration(array $change): array
    {
        foreach (['minutes', 'hours', 'days'] as $unit) {
            if ((int) ($change[$unit] ?? 0) > 0) {
                return [(int) $change[$unit], $unit];
            }
        }

        throw new AssistantMissingInformation(['How long should it wait?']);
    }

    private function text(array $change, string $key): string
    {
        $text = trim((string) ($change[$key] ?? ''));

        if ($text === '') {
            throw new AssistantMissingInformation(['What should that message say?']);
        }

        return Str::limit($text, 1500, '');
    }

    private function tag(AssistantContext $context, array $change): int
    {
        return (int) (Tag::query()->where('business_id', $context->business->id)->whereNull('archived_at')->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) ($change['tag'] ?? '')))])->value('id')
            ?? throw new AssistantMissingInformation(['Which existing tag?']));
    }

    private function newNode(AssistantContext $context, array $change): array
    {
        $node = ['key' => (string) Str::uuid(), 'next' => []];
        $type = (string) ($change['type'] ?? '');

        if ($type === 'wait') {
            [$amount, $unit] = $this->duration($change);

            return $node + ['type' => 'wait', 'config' => ['mode' => 'duration', 'amount' => $amount, 'unit' => $unit]];
        }

        return $node + match ($type) {
            'send_sms' => ['type' => 'send_sms', 'config' => ['body' => $this->text($change, 'message')]],
            'send_email' => ['type' => 'send_email', 'config' => ['subject' => Str::limit(trim((string) ($change['subject'] ?? '')), 190, '') ?: 'A message from ' . $context->business->name, 'body' => $this->text($change, 'message')]],
            'notify_team' => ['type' => 'internal_notification', 'config' => ['message' => Str::limit($this->text($change, 'message'), 250, '')]],
            'add_tag', 'remove_tag' => ['type' => $type, 'config' => ['tag_id' => $this->tag($context, $change)]],
            default => throw new AssistantMissingInformation(['I can add a wait, text, email, tag or team note. Which should it be?']),
        };
    }

    private function condition(AssistantContext $context, array $change, array $following): array
    {
        [$subject, $lane] = match ((string) ($change['condition'] ?? '')) {
            'replied' => ['contact.replied_since_enrollment', 'yes'],
            'not_replied' => ['contact.replied_since_enrollment', 'no'],
            'has_tag' => ['contact.has_tag:' . $this->tag($context, $change), 'yes'],
            default => throw new AssistantMissingInformation(['Which condition: replied, not replied, or has a tag?']),
        };

        return ['key' => (string) Str::uuid(), 'type' => 'if_else', 'config' => ['match' => 'all', 'conditions' => [['subject' => $subject, 'operator' => 'is_true']]], 'yes' => [], 'no' => [], $lane => $following];
    }
}
