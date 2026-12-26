<?php

namespace App\Library\Assistant\Tools\Conversations;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Redactor;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Snippets\MessageSnippetManager;
use Illuminate\Support\Str;

/** The Business's saved replies, so a draft can reuse approved wording. */
final class SnippetsTool extends BaseRead
{
    protected const KEY = 'saved_snippets';

    protected const TITLE = 'Saved snippets';

    protected const MODULE = 'conversations';

    protected const PERMISSIONS = ['chat_box'];

    protected const FEATURES = ['conversations'];

    public function __construct(private readonly MessageSnippetManager $snippets)
    {
    }

    public function description(): string
    {
        return 'List saved message snippets (approved wording) to reuse in a reply. args: query (optional).';
    }

    public function rules(): array
    {
        return ['query' => ['nullable', 'string', 'max:60']];
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $rows = $this->snippets->usable($context->business, 'sms', (string) ($args['query'] ?? ''))->take(8);
        $data = $rows->map(fn ($s): array => ['name' => (string) $s->name, 'text' => Str::limit(Redactor::text((string) $s->sms_body), 300)])->values()->all();

        return new ToolResult($this->key(), ['snippets' => $data], [['label' => 'Snippets', 'value' => (string) count($data)]], [], $data === [] ? ['There are no saved text snippets yet.'] : []);
    }
}
