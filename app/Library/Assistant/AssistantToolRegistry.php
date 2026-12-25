<?php

namespace App\Library\Assistant;

use App\Library\Assistant\Tools\ActionTool;
use App\Library\Assistant\Tools\ReadTool;
use Illuminate\Support\Facades\Validator;

/**
 * The CLOSED set of things the assistant can read or prepare. A capability exists only if a class here implements it
 * against an existing domain seam: the model cannot add a tool, rename one or widen its arguments. Anything it names
 * that is not registered AND available to this actor is refused, and arguments are validated against the tool's own
 * rules with unknown keys dropped.
 */
final class AssistantToolRegistry
{
    /** A limit that no longer applies once the named tool is offered to this actor. */
    private const UNTIL_OFFERED = [
        'publish_website' => 'publishing the website from chat (drafts are prepared; publishing is done on its screen)',
        'send_reply' => 'sending a text, email or message directly from chat (a draft or follow-up is prepared and the customer sends it)',
        'send_newsletter' => 'sending or scheduling an email campaign from chat (a draft is prepared and the customer sends it)',
        'set_automation_state' => 'switching an automation on (it is built as a draft for the customer to review and turn on)',
        'send_document' => 'sending an invoice, proposal or contract from chat',
    ];

    /** What the assistant honestly cannot do — told to the model so it says so instead of improvising. */
    public const UNSUPPORTED = [
        'publishing a Google Business Profile post from chat',
        'taking payments, refunds, or changing billing or plans',
        'changing ad budgets or targeting, or creating ad campaigns',
        'connecting Google, Gmail or Stripe accounts (offer the connection page; never ask for a password)',
        'anything about another business or workspace beyond the agency client list',
    ];

    /** @var array<string, ReadTool> */
    private array $reads = [];

    /** @var array<string, ActionTool> */
    private array $actions = [];

    /**
     * @param  iterable<ReadTool>  $reads
     * @param  iterable<ActionTool>  $actions
     * @param  array<string, array<int, string>>  $moduleKeywords  module => words that make it relevant
     */
    public function __construct(iterable $reads, iterable $actions, private readonly array $moduleKeywords = [])
    {
        foreach ($reads as $tool) {
            $this->assertNewKey($tool->key());
            $this->reads[$tool->key()] = $tool;
        }

        foreach ($actions as $tool) {
            $this->assertNewKey($tool->key());
            $this->actions[$tool->key()] = $tool;
        }
    }

    private function assertNewKey(string $key): void
    {
        // 48 is the width of the stored tool_key column.
        if ($key === '' || strlen($key) > 48 || isset($this->reads[$key]) || isset($this->actions[$key])) {
            throw new \LogicException('Invalid or duplicate assistant tool key: ' . $key);
        }
    }

    public function read(string $key): ?ReadTool
    {
        return $this->reads[$key] ?? null;
    }

    public function action(string $key): ?ActionTool
    {
        return $this->actions[$key] ?? null;
    }

    /** @return array<string, ReadTool> only the readers this actor may use */
    public function availableReads(AssistantContext $context): array
    {
        return $this->rolledOut($context, array_filter($this->reads, fn (ReadTool $t): bool => $t->available($context)), false);
    }

    /** @return array<string, ActionTool> */
    public function availableActions(AssistantContext $context): array
    {
        // Writes are never prepared on a client's behalf while an agency is viewing as them.
        if ($context->viewingAsClient()) {
            return [];
        }

        return $this->rolledOut($context, array_filter($this->actions, fn (ActionTool $t): bool => $t->available($context)), true);
    }

    /**
     * @template T of ReadTool|ActionTool
     *
     * @param  array<string, T>  $tools
     * @return array<string, T>
     */
    private function rolledOut(AssistantContext $context, array $tools, bool $writes): array
    {
        $workspaceId = (int) $context->workspace->id;
        $rollout = app(Rollout\Rollout::class);
        $rows = $rollout->rows($workspaceId);

        return array_filter($tools, fn (ReadTool|ActionTool $t): bool => $rollout->allows($t->key(), $t->definition()->module, $writes, $workspaceId, $rows));
    }

    /** May this write run right now? Checked again at confirmation, so switching a module off stops pending previews. */
    public function permits(AssistantContext $context, string $key): bool
    {
        $tool = $this->actions[$key] ?? null;

        return $tool !== null && ! $context->viewingAsClient() && $tool->available($context)
            && app(Rollout\Rollout::class)->allows($key, $tool->definition()->module, true, (int) $context->workspace->id);
    }

    /**
     * Whether this actor may use one tool. Only that tool's availability is evaluated: some cost a query, and a screen
     * that asks about a few tools (Business Home) must not pay for the whole catalogue.
     */
    public function offers(AssistantContext $context, string $key): bool
    {
        $writes = isset($this->actions[$key]);
        $tool = $this->reads[$key] ?? $this->actions[$key] ?? null;

        if ($tool === null || ($writes && $context->viewingAsClient()) || ! $tool->available($context)) {
            return false;
        }

        // The original tools cost no rollout query here; permits() still applies the emergency stop before anything runs.
        return in_array($key, Rollout\Rollout::BASELINE, true)
            || app(Rollout\Rollout::class)->allows($key, $tool->definition()->module, $writes, (int) $context->workspace->id);
    }

    /** @return list<string> */
    public function unsupported(AssistantContext $context): array
    {
        $offered = $this->availableActions($context);

        return array_values(array_merge(self::UNSUPPORTED, array_values(array_diff_key(self::UNTIL_OFFERED, $offered))));
    }

    /**
     * The catalogue the model sees: authorised tools only. Tools of the modules the message is about are described in
     * full; the rest are only named, which keeps the request small. With no message every tool is described.
     */
    public function catalogue(AssistantContext $context, ?string $message = null): string
    {
        $relevant = $message === null ? null : $this->relevantModules($message);
        $others = [];
        $sections = ['READ tools (call to look things up):' => $this->availableReads($context), 'ACTION tools (propose; the customer approves before anything happens):' => $this->availableActions($context)];
        $lines = [];

        foreach ($sections as $heading => $tools) {
            $lines[] = $heading;

            foreach ($tools as $tool) {
                $module = $tool->definition()->module;

                if ($relevant === null || $module === 'core' || in_array($module, $relevant, true)) {
                    $lines[] = '- ' . $tool->key() . ': ' . $tool->description();
                } else {
                    $others[] = $tool->key();
                }
            }
        }

        if ($others !== []) {
            $lines[] = 'Also available (same rules; if you use one, name it and give the obvious args): ' . implode(', ', $others);
        }

        return implode("\n", $lines);
    }

    /** @return array<int, string> */
    public function relevantModules(string $message): array
    {
        $text = mb_strtolower($message);
        $found = [];

        foreach ($this->moduleKeywords as $module => $words) {
            foreach ($words as $word) {
                if (preg_match('/(?<![a-z])' . preg_quote($word, '/') . '/u', $text) === 1) {
                    $found[] = $module;

                    break;
                }
            }
        }

        return $found;
    }

    /** Every registered capability with its declared facts, for the capability API and report. */
    public function describe(AssistantContext $context): array
    {
        $out = [];

        foreach (['read' => $this->availableReads($context), 'action' => $this->availableActions($context)] as $type => $tools) {
            foreach ($tools as $key => $tool) {
                $out[] = [
                    'key' => $key,
                    'kind' => $type,
                    'description' => $tool->description(),
                    'requires_confirmation' => $type === 'action',
                    'mode' => $tool instanceof ActionTool ? $tool->mode() : null,
                    'input_schema' => Capability\InputSchema::fromRules($tool->rules()),
                ] + $tool->definition()->toArray();
            }
        }

        return $out;
    }

    /**
     * Validate a model-supplied argument set against a tool's own rules. Returns only keys the rules name.
     *
     * @param  array<string, mixed>  $rules
     * @param  mixed  $args
     * @return array<string, mixed>
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validate(array $rules, mixed $args): array
    {
        $args = is_array($args) ? array_intersect_key($args, $rules) : [];

        return Validator::make($args, $rules)->validate();
    }
}
