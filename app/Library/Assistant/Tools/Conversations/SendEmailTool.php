<?php

namespace App\Library\Assistant\Tools\Conversations;

use App\DTO\BusinessEmail\BusinessEmailSendRequest;
use App\Enums\BusinessEmail\BusinessEmailMessageStatus;
use App\Enums\BusinessEmail\BusinessEmailSource;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\BusinessEmail\BusinessEmailSender;
use App\Library\Conversations\UnifiedEmailInbox;
use App\Models\AssistantActionProposal;
use App\Models\BusinessEmailMessage;
use App\Models\Contacts;
use Illuminate\Support\Facades\DB;

/** One email, to a contact or as a reply in a thread, shown in full and sent only on approval. */
final class SendEmailTool extends BaseAction
{
    use RefusesInDemo;

    protected const KEY = 'send_email';

    protected const TITLE = 'Send an email';

    protected const MODULE = 'conversations';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['chat_box', 'view_contact'];

    protected const FEATURES = ['conversations'];

    public function __construct(private readonly UnifiedEmailInbox $inbox)
    {
    }

    public function description(): string
    {
        return 'Email one person, or reply in an email thread. args: contact (name or handle) OR thread (handle from email_conversations), subject, body (the exact text to send).';
    }

    public function rules(): array
    {
        return ['contact' => ['nullable', 'string', 'max:80'], 'thread' => ['nullable', 'string', 'max:32'], 'subject' => ['nullable', 'string', 'max:150'], 'body' => ['required', 'string', 'min:2', 'max:5000']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $body = trim((string) $args['body']);

        if (str_contains($body, '{{') || str_contains((string) ($args['subject'] ?? ''), '{{')) {
            throw new AssistantActionRefused('placeholder', 'The email still contains a placeholder like {{name}}. Write the exact text to send.');
        }

        $original = null;
        $contact = null;

        if (! empty($args['thread'])) {
            $thread = $this->inbox->threads($context->business, (int) $context->user->id)->first(fn (array $t): bool => hash_equals(AssistantHandles::for($context, 'email', $t['key']), (string) $args['thread']))
                ?? throw new AssistantActionRefused('thread_gone', 'That email conversation is not available.');
            $original = $thread['latest'];
        } elseif (! empty($args['contact'])) {
            $contact = $this->contactOrRefuse($context, $this->oneContact($context, (string) $args['contact'])['uid']);
        } else {
            throw new AssistantMissingInformation(['Who should receive this email?']);
        }

        $subject = trim((string) ($args['subject'] ?? '')) ?: ($original ? 'Re: ' . preg_replace('/^(re:\s*)+/i', '', (string) $original->subject) : '');

        if ($subject === '') {
            throw new AssistantMissingInformation(['What subject should the email have?']);
        }

        $to = $original ? (string) ($original->direction === 'inbound' ? $original->from_email : $original->to_email) : (string) (app(\App\Library\Contacts\ContactEmailIdentity::class)->status($contact)['email'] ?? '');

        if ($to === '') {
            throw new AssistantActionRefused('no_email', 'That contact has no email address.');
        }

        return new ActionPreview(
            title: $original ? 'Reply by email' : 'Send email',
            lines: [$this->line('To', $to), $this->line('Subject', $subject), $this->line('Message', $body)],
            effects: ['The email is sent from your connected address and cannot be taken back.', 'Addresses that opted out are refused.'],
            recipients: [$to],
            cost: null,
            resolved: ['contact_uid' => $contact?->uid, 'message_uid' => $original?->uid, 'subject' => $subject, 'body' => $body, 'to' => $to],
            confirmLabel: 'Send',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        [$original, $contact] = $this->target($context, $resolved);

        // A newer message in the thread, or a changed address, changes what was approved.
        return [
            $original === null ? null : $this->inbox->visible($context->business, (int) $context->user->id)
                ->where(fn ($q) => $q->where('provider_thread_id', UnifiedEmailInbox::threadKey($original))->orWhere('uid', UnifiedEmailInbox::threadKey($original)))->max('id'),
            $contact === null ? null : (app(\App\Library\Contacts\ContactEmailIdentity::class)->status($contact)['email'] ?? null),
        ];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        [$original, $contact] = $this->target($context, $resolved);
        $proposalUid = (string) $resolved['_proposal_uid'];
        $url = $this->url($context, 'customer.workspaces.businesses.conversations.index');
        $link = $url === null ? null : $url . '?channel=email';
        $request = new BusinessEmailSendRequest(
            business: $context->business,
            contact: $contact,
            subject: $resolved['subject'],
            bodyText: $resolved['body'],
            // One logical email per approval, however often anything is retried.
            operationKey: 'grove:' . $proposalUid,
            source: BusinessEmailSource::Manual,
            sentByUserId: (int) $context->user->id,
            inResponseTo: $original,
        );

        DB::afterCommit(function () use ($request, $proposalUid, $link): void {
            try {
                $message = app(BusinessEmailSender::class)->send($request);
                $sent = $message->status === BusinessEmailMessageStatus::Accepted;
                $note = $sent ? 'The email was sent.' : ($message->failure_category?->customerMessage() ?? 'We could not confirm the email was sent. Check your sent mail before trying again.');
            } catch (\App\Exceptions\BusinessEmail\BusinessEmailSendRefusedException $e) {
                [$sent, $note] = [false, 'The email was not sent: ' . $e->userMessage()];
            } catch (\Throwable $e) {
                report($e);
                [$sent, $note] = [false, 'We could not confirm the email was sent. Check your sent mail before sending again.'];
            }

            AssistantActionProposal::query()->where('uid', $proposalUid)->update(['result' => json_encode(['ok' => $sent, 'message' => $note, 'url' => $link, 'details' => []])]);
        });

        return new ActionOutcome('The email is being sent.', $link);
    }

    /** @return array{0: ?BusinessEmailMessage, 1: ?Contacts} re-read under this actor's reach */
    private function target(AssistantContext $context, array $resolved): array
    {
        if ($resolved['message_uid'] === null) {
            return [null, $this->contactOrRefuse($context, (string) $resolved['contact_uid'])];
        }

        $original = $this->inbox->visible($context->business, (int) $context->user->id)->where('uid', $resolved['message_uid'])->first()
            ?? throw new AssistantActionRefused('thread_gone', 'That email conversation is no longer available, so nothing was sent.');

        return [$original, $original->contact_id === null ? null : Contacts::query()->where('business_id', $context->business->id)->find($original->contact_id)];
    }
}
