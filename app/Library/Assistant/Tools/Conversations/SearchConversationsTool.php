<?php

namespace App\Library\Assistant\Tools\Conversations;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Contacts\ContactDirectory;
use App\Library\Crm\CrmLocationScope;
use App\Models\ChatBox;
use Illuminate\Support\Facades\DB;

/** Find text conversations by the person's name or number, among those this actor can see. */
final class SearchConversationsTool extends BaseRead
{
    protected const KEY = 'search_conversations';

    protected const TITLE = 'Search conversations';

    protected const MODULE = 'conversations';

    protected const PERMISSIONS = ['chat_box'];

    protected const FEATURES = ['conversations'];

    public function __construct(private readonly ContactDirectory $directory, private readonly CrmLocationScope $locations)
    {
    }

    public function description(): string
    {
        return 'Find conversations. args: query (contact name or number, optional; omit for the most recent). Returns opaque handles and dates, not names or text.';
    }

    public function rules(): array
    {
        return ['query' => ['nullable', 'string', 'max:60']];
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $boxes = ChatBox::query()->where('business_id', $context->business->id);
        $this->locations->restrict($boxes, $context->business, (int) $context->user->id, 'location_id');
        $query = trim((string) ($args['query'] ?? ''));

        if ($query !== '') {
            $found = $this->directory->search($context->business, $query, 10, (int) $context->user->id);
            $boxes->whereIn('to', array_map(fn (array $c): string => preg_replace('/\D+/', '', (string) $c['phone']), $found));
        }

        $rows = $boxes->orderByDesc('updated_at')->limit(8)->get(['id', 'uid', 'to', 'updated_at']);
        $names = $rows->isEmpty() ? [] : ChatBox::displayNamesFor($context->business, $rows->all());
        $counts = $rows->isEmpty() ? collect() : DB::table('chat_box_messages')->whereIn('box_id', $rows->pluck('id'))->selectRaw('box_id, count(*) as total')->groupBy('box_id')->pluck('total', 'box_id');
        $links = [];
        $data = [];

        foreach ($rows as $row) {
            $name = (string) ($names[$row->id] ?? $row->to);
            $data[] = ['handle' => AssistantHandles::for($context, 'conversation', (string) $row->uid), 'last_activity' => $row->updated_at?->toDateString(), 'messages' => (int) ($counts[$row->id] ?? 0)];

            if ($url = $this->url($context, 'customer.workspaces.businesses.conversations.index')) {
                $links[] = ['label' => $name, 'url' => $url . '?conversation=' . urlencode((string) $row->uid)];
            }
        }

        return new ToolResult($this->key(), ['count' => count($data), 'conversations' => $data], [['label' => 'Conversations found', 'value' => (string) count($data)]], $links, $data === [] ? ['No conversation matched.'] : []);
    }
}
