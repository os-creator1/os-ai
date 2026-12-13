<?php

namespace App\Library\Snippets;

use App\Library\Automation\Workflow\Contracts\NodeExecutionOutcome;
use App\Library\Automation\Workflow\Runtime\ContactMergeFields;
use App\Models\AutomationEnrollment;
use App\Models\AutomationWorkflowNode;
use App\Models\Business;
use App\Models\Contacts;

/**
 * The shared brain of the snippet-aware Send SMS and Send email executors:
 * decide what the step says, render it for THIS contact and run, and either
 * hand back a complete message or the outcome that stops the step (a wait for a
 * missing value, or a refusal).
 *
 * `inspect()` has no side effects (the recheck action uses it too). `prepare()`
 * is what an executor calls: on a missing value it pauses the step and raises
 * the one task; on success it closes that task.
 *
 * Nothing here sends. A prepared message still goes through the dispatchers,
 * whose own final check (OutboundMessageGuard) refuses any "{{…}}" left in it.
 */
class SnippetStepRunner
{
    public function __construct(
        private readonly SnippetStepContent $content,
        private readonly SnippetRenderer $renderer,
        private readonly SnippetWaitService $waits,
    ) {
    }

    /**
     * @return array{problem: ?string, subject: ?string, body: string, htmlBody: ?string, label: string, missing: list<array{token: string, label: string, reason: string}>, unknown: list<string>}
     */
    public function inspect(array $config, AutomationEnrollment $enrollment, Business $business, Contacts $contact, string $channel): array
    {
        $step = $this->content->resolve($config, $business, $channel);

        $empty = ['problem' => $step['problem'], 'subject' => null, 'body' => '', 'htmlBody' => null, 'label' => $step['label'], 'missing' => [], 'unknown' => []];

        if ($step['problem'] !== null) {
            return $empty;
        }

        $context = SnippetContext::forEnrollment($enrollment, $business, $contact);

        // A step the person WROTE here may still use the classic `{first_name}` tags its picker inserts; they are
        // translated for this contact first, so "Write new" keeps every personalisation the old steps had.
        $classic = fn (?string $text): ?string => $text === null || ! SnippetStepContent::isWritten($config) ? $text : ContactMergeFields::legacy($text, $contact);

        $body = $this->renderer->render((string) $classic($step['body']), $context, $step['fallback']);
        $subject = $step['subject'] === null ? null : $this->renderer->render((string) $classic($step['subject']), $context, $step['fallback']);

        $missing = [];
        $unknown = array_merge($body->unknown, $subject?->unknown ?? []);

        foreach ([$subject, $body] as $render) {
            if ($render === null) {
                continue;
            }

            foreach ($render->missing as $token) {
                $missing[$token] = ['token' => $token, 'label' => SnippetCatalog::has($token) ? SnippetCatalog::label($token) : $token, 'reason' => 'missing'];
            }

            foreach ($render->ambiguous as $token) {
                $missing[$token] = ['token' => $token, 'label' => SnippetCatalog::has($token) ? SnippetCatalog::label($token) : $token, 'reason' => 'ambiguous'];
            }
        }

        return [
            'problem' => null,
            'subject' => $subject === null ? null : $this->singleLine($subject->text),
            'body' => $body->text,
            'htmlBody' => $channel === 'email' ? SnippetRenderer::toHtml($body->text) : null,
            'label' => $step['label'],
            'missing' => array_values($missing),
            'unknown' => array_values(array_unique($unknown)),
        ];
    }

    /**
     * @return array{subject: ?string, body: string, htmlBody: ?string}|NodeExecutionOutcome
     */
    public function prepare(AutomationWorkflowNode $node, AutomationEnrollment $enrollment, Business $business, Contacts $contact, string $channel): array|NodeExecutionOutcome
    {
        $config = is_array($node->config) ? $node->config : [];
        $result = $this->inspect($config, $enrollment, $business, $contact, $channel);

        if ($result['problem'] !== null) {
            return NodeExecutionOutcome::failed($result['problem']);
        }

        if ($result['unknown'] !== []) {
            // Nothing a contact's data can fix: a token no one can resolve. Never sent, never waits.
            return NodeExecutionOutcome::failed('unresolved_variable: ' . implode(', ', array_map(fn (string $t): string => '{{' . $t . '}}', $result['unknown'])));
        }

        if ($result['missing'] !== []) {
            return $this->waits->park($node, $enrollment, $business, $contact, $channel, $result['label'], $result['missing']);
        }

        $this->waits->resolved($business, $enrollment, $node);

        return ['subject' => $result['subject'], 'body' => $result['body'], 'htmlBody' => $result['htmlBody']];
    }

    private function singleLine(string $subject): string
    {
        return trim(preg_replace('/\s+/', ' ', $subject) ?? $subject);
    }
}
