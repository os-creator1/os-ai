<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\ToolResult;
use App\Library\GbpAutopilot\Actions\CompetitorGaps;
use App\Models\Workspace;

final class CompetitorGapsRead extends GbpRead
{
    protected const KEY = 'gbp_competitor_gaps';

    protected const TITLE = 'Nearby competitor gaps';

    public function description(): string
    {
        return 'Where nearby competitors are ahead of one business, from stored map scans. args: client (business name, optional).';
    }

    public function rules(): array
    {
        return ['client' => ['nullable', 'string', 'max:120']];
    }

    protected function answer(AssistantContext $context, Workspace $manager, array $args): ToolResult
    {
        try {
            $business = $this->scope->one($context, $manager, $args['client'] ?? null);
        } catch (AssistantMissingInformation $e) {
            return ToolResult::unavailable($this->key(), implode(' ', $e->questions));
        }
        $result = app(CompetitorGaps::class)->run($context->user, $manager, ['client' => $business->uid]);

        return new ToolResult($this->key(), ['business' => $business->name, 'summary' => $result['message']],
            [['label' => 'Business', 'value' => (string) $business->name]], $this->link($manager),
            ['Stored scans only; a new scan has a cost and is started on the Rankings screen.']);
    }
}
