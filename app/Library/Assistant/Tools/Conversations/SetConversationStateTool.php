<?php

namespace App\Library\Assistant\Tools\Conversations;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Crm\CrmLocationScope;
use App\Library\Workspace\WorkspaceManager;
use App\Models\ChatBox;
use App\Models\ChatBoxNote;
use App\Models\User;
use App\Models\WorkspaceMembership;
use Illuminate\Support\Facades\DB;

/** Close, reopen, mark unread or assign one text conversation: the same columns and thread notes the inbox writes. */
final class SetConversationStateTool extends BaseAction
{
    protected const KEY = 'set_conversation_state';

    protected const TITLE = 'Organise a conversation';

    protected const MODULE = 'conversations';

    protected const PERMISSIONS = ['chat_box', 'view_contact'];

    protected const FEATURES = ['conversations'];

    public function __construct(private readonly CrmLocationScope $locations, private readonly WorkspaceManager $workspaces)
    {
    }

    public function description(): string
    {
        return 'Close, reopen, mark unread or assign a text conversation. args: contact, state (closed|open|unread|assigned), assignee (teammate name, for assigned).';
    }

    public function rules(): array
    {
        return ['contact' => ['required', 'string', 'max:120'], 'state' => ['required', 'in:closed,open,unread,assigned'], 'assignee' => ['nullable', 'string', 'max:120']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $found = $this->oneContact($context, (string) $args['contact']);
        $box = $this->boxes($context)->where('to', preg_replace('/\D+/', '', (string) $found['phone']))->orderByDesc('updated_at')->first()
            ?? throw new AssistantActionRefused('no_conversation', 'There is no text conversation with this contact.');
        $assignee = null;

        if ($args['state'] === 'assigned') {
            $assignee = $this->teammate($context, (string) ($args['assignee'] ?? ''));
        }

        $after = match ($args['state']) {
            'closed' => 'Closed',
            'open' => 'Open',
            'unread' => 'Unread',
            default => 'Assigned to ' . $this->name($assignee),
        };

        return new ActionPreview(
            title: 'Update conversation',
            lines: [$this->line('Conversation', $this->label($found)), $this->line('After', $after)],
            effects: ['Nothing is sent to the contact.'],
            recipients: [],
            cost: null,
            resolved: ['box_uid' => (string) $box->uid, 'state' => $args['state'], 'assignee_id' => $assignee?->id],
            confirmLabel: 'Apply',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $box = $this->box($context, (string) $resolved['box_uid']);

        return [(string) $box->getRawOriginal('closed_at'), (int) $box->assigned_user_id];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $box = $this->box($context, (string) $resolved['box_uid']);
        $row = DB::table('chat_boxes')->where('id', $box->id)->where('business_id', $context->business->id);
        $note = null;

        if ($resolved['state'] === 'unread') {
            $row->update(['notification' => DB::raw('GREATEST(notification, 1)')]);
        } elseif ($resolved['state'] === 'assigned') {
            $person = $this->assignable($context)->firstWhere('id', $resolved['assignee_id'])
                ?? throw new AssistantActionRefused('assignee_gone', 'That teammate can no longer be assigned here.');
            $row->update(['assigned_user_id' => $person->id]);
            $note = [ChatBoxNote::KIND_ASSIGNMENT, 'Assigned to ' . $this->name($person)];
        } else {
            $closed = $resolved['state'] === 'closed';
            $row->update(['closed_at' => $closed ? now() : null]);
            $note = [ChatBoxNote::KIND_STATUS, $closed ? 'Conversation closed' : 'Conversation reopened'];
        }

        if ($note !== null) {
            ChatBoxNote::create(['box_id' => $box->id, 'business_id' => $context->business->id, 'user_id' => $context->user->id, 'kind' => $note[0], 'body' => $note[1]]);
        }

        return new ActionOutcome('The conversation was updated.', $this->url($context, 'customer.workspaces.businesses.conversations.index'));
    }

    private function boxes(AssistantContext $context)
    {
        $query = ChatBox::query()->where('business_id', $context->business->id);
        $this->locations->restrict($query, $context->business, (int) $context->user->id, 'location_id');

        return $query;
    }

    private function box(AssistantContext $context, string $uid): ChatBox
    {
        return $this->boxes($context)->where('uid', $uid)->first()
            ?? throw new AssistantActionRefused('conversation_gone', 'That conversation is no longer available, so nothing was changed.');
    }

    /** Active members of this Workspace who may open this Business, plus the owner: the inbox's own rule. */
    private function assignable(AssistantContext $context): \Illuminate\Support\Collection
    {
        $ids = WorkspaceMembership::query()->where('workspace_id', $context->workspace->id)->where('is_active', true)->whereNull('removed_at')->pluck('user_id')->all();
        $ids[] = $context->workspace->owner_user_id;

        return User::query()->whereIn('id', array_unique(array_filter($ids)))->where('status', true)->orderBy('first_name')->get()
            ->filter(fn (User $u): bool => $this->workspaces->userCanAccessBusiness((int) $u->id, $context->business))->values();
    }

    private function teammate(AssistantContext $context, string $name): User
    {
        $all = $this->assignable($context);
        $needle = mb_strtolower(trim($name));
        $matches = $needle === '' ? collect() : $all->filter(fn (User $u): bool => str_contains(mb_strtolower($this->name($u)), $needle));

        return $matches->count() === 1 ? $matches->first()
            : throw new AssistantMissingInformation(['Assign it to whom?'], ($matches->isEmpty() ? $all : $matches)->map(fn (User $u): string => $this->name($u))->take(8)->values()->all());
    }

    private function name(User $u): string
    {
        return trim($u->first_name . ' ' . $u->last_name) ?: (string) $u->email;
    }
}
