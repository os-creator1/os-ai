<?php

namespace App\Library\Assistant\Tools\Conversations;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Blocks\DraftsContent;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Conversations\ConversationSender;
use App\Library\Crm\CrmLocationScope;
use App\Models\AssistantActionProposal;
use App\Models\ChatBox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Send one approved text reply in an existing conversation, through the same ConversationSender the inbox uses (opt-out,
 * wallet, readiness and managed delivery). The send happens AFTER the approval is recorded, so a crash in between can
 * only lose the text, never send it twice.
 */
final class SendReplyTool extends BaseAction implements DraftsContent
{
    use RefusesInDemo;

    protected const KEY = 'send_reply';

    protected const TITLE = 'Send a text reply';

    protected const MODULE = 'conversations';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['chat_box', 'view_contact'];

    protected const FEATURES = ['conversations'];

    public function __construct(private readonly CrmLocationScope $locations)
    {
    }

    public function description(): string
    {
        return 'SEND a text message in an existing conversation after the customer approves the exact wording. args: contact (name or number), message.';
    }

    public function rules(): array
    {
        return ['contact' => ['required', 'string', 'max:120'], 'message' => ['required', 'string', 'min:1', 'max:1200']];
    }

    public function blocks(array $args): array
    {
        return [Blocks::draft('sms_draft', trim((string) $args['message']), null, $this->key(), $args)];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $message = trim((string) $args['message']);

        if (str_contains($message, '{{')) {
            throw new AssistantActionRefused('placeholder', 'The message still contains a placeholder like {{name}}. Write the exact text to send.');
        }

        $contact = $this->oneContact($context, (string) $args['contact']);
        $box = $this->conversationFor($context, (string) $contact['phone']);

        return new ActionPreview(
            title: 'Send text message',
            lines: [$this->line('To', $this->label($contact) . ' (' . $contact['phone'] . ')'), $this->line('Message', $message)],
            effects: ['The text is sent now and cannot be taken back.', 'Your usual messaging charges apply, and opted-out numbers are refused.'],
            recipients: [$this->label($contact)],
            cost: null,
            resolved: ['box_uid' => (string) $box->uid, 'message' => $message],
            confirmLabel: 'Send',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $box = $this->box($context, (string) $resolved['box_uid']);

        // A new message in the thread changes what "the right reply" is.
        return [(string) $box->to, (int) DB::table('chat_box_messages')->where('box_id', $box->id)->max('id')];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $box = $this->box($context, (string) $resolved['box_uid']);
        $proposalUid = (string) $resolved['_proposal_uid'];
        // One logical message per approval, however often anything is retried.
        $sendUid = \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_OID, 'grove-send:' . $proposalUid)->toString();
        $url = $this->url($context, 'customer.workspaces.businesses.conversations.index');
        $link = $url === null ? null : $url . '?conversation=' . urlencode((string) $box->uid);

        DB::afterCommit(function () use ($box, $resolved, $sendUid, $proposalUid, $link): void {
            try {
                $response = app(ConversationSender::class)->reply($box, $resolved['message'], null, $sendUid)->getData(true);
                $sent = ($response['status'] ?? '') === 'success';
                $note = $sent ? 'The message was sent.' : 'The message was not sent: ' . ($response['message'] ?? 'it was refused.');
            } catch (\Throwable $e) {
                report($e);
                [$sent, $note] = [false, 'We could not confirm the message was sent. Check the conversation before sending again.'];
            }

            AssistantActionProposal::query()->where('uid', $proposalUid)->update(['result' => json_encode(['ok' => $sent, 'message' => $note, 'url' => $link, 'details' => []])]);
        });

        return new ActionOutcome('The message is being sent.', $link);
    }

    private function conversationFor(AssistantContext $context, string $phone): ChatBox
    {
        $query = ChatBox::query()->where('business_id', $context->business->id)->where('to', preg_replace('/\D+/', '', $phone));
        $this->locations->restrict($query, $context->business, (int) $context->user->id, 'location_id');

        return $query->orderByDesc('updated_at')->first()
            ?? throw new AssistantActionRefused('no_conversation', 'There is no text conversation with this contact yet. Start it from the inbox.');
    }

    private function box(AssistantContext $context, string $uid): ChatBox
    {
        $query = ChatBox::query()->where('business_id', $context->business->id)->where('uid', $uid);
        $this->locations->restrict($query, $context->business, (int) $context->user->id, 'location_id');

        return $query->first() ?? throw new AssistantActionRefused('conversation_gone', 'That conversation is no longer available, so nothing was sent.');
    }
}
