<?php

namespace App\Library\Assistant\Tools\Marketing;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Newsletters\AudienceResolver;

/** How many people each list would actually reach by email, after suppression. No addresses are returned. */
final class AudiencePreviewTool extends BaseRead
{
    protected const KEY = 'email_audiences';

    protected const TITLE = 'Email audience counts';

    protected const MODULE = 'marketing';

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    public function __construct(private readonly AudienceResolver $audiences)
    {
    }

    public function description(): string
    {
        return 'Email recipient counts per contact list (suppressed and unsubscribed excluded). No args. Email is billed by your plan; no per-send price is estimated.';
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $rows = [];

        foreach ($this->audiences->lists($context->business) as $list) {
            $id = (int) (is_array($list) ? ($list['id'] ?? 0) : ($list->id ?? 0));
            $resolved = $this->audiences->resolve($context->business, $id);
            $recipients = $resolved['recipients'] ?? $resolved;
            $rows[] = ['list' => (string) (is_array($list) ? ($list['name'] ?? '') : ($list->name ?? '')), 'recipients' => count($recipients)];

            if (count($rows) >= 15) {
                break;
            }
        }

        return new ToolResult($this->key(), ['lists' => $rows], array_map(fn (array $r): array => ['label' => $r['list'], 'value' => $r['recipients'] . ' recipients'], array_slice($rows, 0, 8)), [], $rows === [] ? ['There are no contact lists yet.'] : []);
    }
}
