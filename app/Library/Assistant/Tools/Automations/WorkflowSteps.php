<?php

namespace App\Library\Assistant\Tools\Automations;

use App\Library\Assistant\AssistantContext;
use App\Library\Automation\Workflow\WorkflowLocationAuthority;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;

/** Shared reading of a workflow definition: which workflows the actor may touch, and its steps in numbered order. */
trait WorkflowSteps
{
    protected function workflows(AssistantContext $context): \Illuminate\Database\Eloquent\Builder
    {
        $query = AutomationWorkflow::query()->where('business_id', $context->business->id)->whereNull('archived_at');
        app(WorkflowLocationAuthority::class)->restrictListing($query, (int) $context->user->id, $context->business);

        return $query;
    }

    protected function workflowNamed(AssistantContext $context, string $name): AutomationWorkflow
    {
        $needle = mb_strtolower(trim($name));
        $exact = $this->workflows($context)->whereRaw('LOWER(name) = ?', [$needle])->limit(2)->get();
        $matches = $exact->isNotEmpty() ? $exact : $this->workflows($context)->whereRaw('LOWER(name) LIKE ?', ['%' . addcslashes($needle, '%_\\') . '%'])->limit(8)->get();

        if ($matches->count() !== 1) {
            throw new \App\Library\Assistant\AssistantMissingInformation(['Which automation?'], ($matches->isEmpty() ? $this->workflows($context)->limit(8)->get() : $matches)->pluck('name')->all());
        }

        return $matches->first();
    }

    /** The version a person would be editing: the draft when there is one, otherwise what is published. */
    protected function latestVersion(AutomationWorkflow $workflow): ?AutomationWorkflowVersion
    {
        return AutomationWorkflowVersion::query()->where('workflow_id', $workflow->id)->orderByDesc('version_number')->first();
    }

    /** @return array<int, string> one sentence per step, numbered the way edits refer to them */
    protected function outline(array $definition): array
    {
        $out = [];
        $walk = function (array $nodes, string $prefix) use (&$walk, &$out): void {
            foreach ($nodes as $node) {
                $out[] = (count($out) + 1) . '. ' . $prefix . $this->sentence($node);

                foreach (['yes' => 'Yes → ', 'no' => 'No → '] as $lane => $label) {
                    if (! empty($node[$lane])) {
                        $walk($node[$lane], $prefix . $label);
                    }
                }

                if (! empty($node['next'])) {
                    $walk($node['next'], $prefix);
                }
            }
        };
        $walk((array) ($definition['root']['next'] ?? []), '');

        return $out;
    }

    private function sentence(array $node): string
    {
        $config = (array) ($node['config'] ?? []);
        // The person approves these words, so all of them are shown.
        $text = fn (string $key): string => '"' . (string) ($config[$key] ?? 'saved snippet') . '"';

        return match ((string) ($node['type'] ?? '')) {
            'wait' => 'Wait ' . ($config['amount'] ?? '?') . ' ' . ($config['unit'] ?? ''),
            'send_sms' => 'Send a text ' . $text('body'),
            'send_email' => 'Send an email, subject ' . $text('subject') . ', saying ' . $text('body'),
            'internal_notification' => 'Tell the team ' . $text('message'),
            'if_else' => 'If ' . str_replace(['contact.', '_', ':'], ['', ' ', ' '], (string) ($config['conditions'][0]['subject'] ?? 'a condition')),
            default => ucfirst(str_replace('_', ' ', (string) ($node['type'] ?? 'step'))),
        };
    }
}
