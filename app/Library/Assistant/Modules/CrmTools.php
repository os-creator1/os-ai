<?php

namespace App\Library\Assistant\Modules;

final class CrmTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'crm';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\Crm\PipelineOverviewTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\Crm\MoveOpportunitiesTool::class,
            \App\Library\Assistant\Tools\Crm\CreateOpportunityTool::class,
            \App\Library\Assistant\Tools\Crm\MoveOpportunityTool::class,
            \App\Library\Assistant\Tools\Crm\UpdateOpportunityTool::class,
            \App\Library\Assistant\Tools\Crm\CreatePipelineTool::class,
            \App\Library\Assistant\Tools\Crm\SetOpportunityStatusTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['opportunity', 'opportunities', 'deal', 'deals', 'pipeline', 'stage', 'stalled', 'sales', 'won', 'lost'];
    }
}
