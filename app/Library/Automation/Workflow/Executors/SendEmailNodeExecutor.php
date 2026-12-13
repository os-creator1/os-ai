<?php

namespace App\Library\Automation\Workflow\Executors;

use App\Enums\Automation\Workflow\WorkflowNodeType;
use App\Library\Automation\Workflow\Contracts\NodeExecutionOutcome;
use App\Library\Automation\Workflow\Contracts\NodeExecutor;
use App\Library\Automation\Workflow\Runtime\AutomationEmailDispatcher;
use App\Library\Automation\Workflow\Runtime\AutomationMergeContextFactory;
use App\Library\Automation\Workflow\Runtime\ContactMergeFields;
use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Library\Newsletters\EmailContent;
use App\Library\Snippets\SnippetStepContent;
use App\Library\Snippets\SnippetStepRunner;
use App\Library\Newsletters\EmailRenderer;
use App\Library\Newsletters\EmailSuppression;
use App\Models\AutomationEnrollment;
use App\Models\AutomationWorkflowNode;
use App\Models\Business;
use App\Models\Contacts;

/**
 * Automations V2 — the Send email action.
 *
 * A v2 `send_email` node stores a subject and a body, and nothing about who sends.
 * HOW it is sent — the Business Email foundation's one door, the deterministic
 * operation key from the claimed step run, the pinned Location, the outcome
 * semantics — lives in AutomationEmailDispatcher, shared with every other action
 * that emails a link.
 *
 * Side-effect class External: an interrupted send is never re-run
 * (WorkflowRecoveryService).
 */
class SendEmailNodeExecutor implements NodeExecutor
{
    public function __construct(private readonly AutomationEmailDispatcher $email)
    {
    }

    /** @param array<string, mixed> $rich */
    private function sendRich(AutomationWorkflowNode $node, AutomationEnrollment $enrollment, Business $business, Contacts $contact, string $subject, array $rich): NodeExecutionOutcome
    {
        if ($subject === '' || EmailContent::isEmpty($rich['content'])) {
            return NodeExecutionOutcome::skipped('send_config_invalid');
        }

        $unsubscribe = null;

        if ($rich['unsubscribe']) {
            $address = app(BusinessEmailContactResolver::class)->singleAddressFor($contact);

            if ($address !== null && EmailSuppression::isSuppressed((int) $business->id, $address)) {
                return NodeExecutionOutcome::skipped('contact_unsubscribed');
            }

            $unsubscribe = $address === null ? null : EmailSuppression::url((int) $business->id, $address);
        }

        // A step converted from classic text may still hold {FIRST_NAME} / {first_name}: translate them first.
        $legacy = static fn (string $s): string => ContactMergeFields::legacy($s, $contact);
        $rich['content'] = EmailContent::mapText($rich['content'], $legacy);
        $subject = $legacy($subject);

        $context = app(AutomationMergeContextFactory::class)->for($enrollment, $business, $contact);
        // Images are resolved from this Business's own library at send time, whatever the saved config says.
        $rich['content'] = app(\App\Library\Newsletters\EmailAssets::class)->enforceOwnership($business, $rich['content']);
        $out = app(EmailRenderer::class)->render($rich['content'], $subject, null, $context, $unsubscribe, (string) $business->name);

        if (trim($out['subject']) === '' || trim($out['text']) === '') {
            return NodeExecutionOutcome::skipped('rendered_content_empty');
        }

        return $this->email->send($node, $enrollment, $business, $contact, $out['subject'], $out['text'], $out['html']);
    }

    public function handles(): WorkflowNodeType
    {
        return WorkflowNodeType::SendEmail;
    }

    public function execute(
        AutomationWorkflowNode $node,
        AutomationEnrollment $enrollment,
        Business $business,
        Contacts $contact,
    ): NodeExecutionOutcome {
        $config = is_array($node->config) ? $node->config : [];

        // "Write new" / "Use a snippet" steps: rendered and checked by the snippet engine, values escaped for
        // the HTML part. Steps saved before that have no `source` and keep the paths below untouched.
        // (A written step that carries a Simple/Designed email design keeps the designed-email path below.)
        if (SnippetStepContent::isSnippetAware($config) && (SnippetStepContent::usesSnippet($config) || trim((string) ($config['email_json'] ?? '')) === '')) {
            $prepared = app(SnippetStepRunner::class)->prepare($node, $enrollment, $business, $contact, 'email');

            if ($prepared instanceof NodeExecutionOutcome) {
                return $prepared;
            }

            return $this->email->send($node, $enrollment, $business, $contact, (string) $prepared['subject'], $prepared['body'], $prepared['htmlBody']);
        }

        $subject = is_string($config['subject'] ?? null) ? trim((string) $config['subject']) : '';

        // Simple / Designed email: the step carries its OWN copy of the content
        // (`email_json`). Steps without it are classic plain-text emails and send exactly as before.
        $rich = EmailContent::fromStepConfig($config);

        if ($rich !== null) {
            return $this->sendRich($node, $enrollment, $business, $contact, $subject, $rich);
        }

        $body = is_string($config['body'] ?? null) ? trim((string) $config['body']) : '';

        if ($subject === '' || $body === '') {
            return NodeExecutionOutcome::skipped('send_config_invalid');
        }

        $subject = ContactMergeFields::renderForEnrollment($subject, $contact, $enrollment, $business);
        $body = ContactMergeFields::renderForEnrollment($body, $contact, $enrollment, $business);

        if (trim($subject) === '' || trim($body) === '') {
            return NodeExecutionOutcome::skipped('rendered_content_empty');
        }

        return $this->email->send(
            $node,
            $enrollment,
            $business,
            $contact,
            $subject,
            $body,
        );
    }
}
