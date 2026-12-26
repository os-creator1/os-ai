<?php

namespace App\Library\Assistant\Modules;

final class AutomationsTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'automations';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\AutomationsStatusTool::class,
            \App\Library\Assistant\Tools\Automations\ExplainAutomationTool::class,
            \App\Library\Assistant\Tools\Automations\AutomationHistoryTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\PrepareAutomationTool::class,
            \App\Library\Assistant\Tools\Automations\BuildAutomationTool::class,
            \App\Library\Assistant\Tools\Automations\EditAutomationTool::class,
            \App\Library\Assistant\Tools\Automations\DuplicateAutomationTool::class,
            \App\Library\Assistant\Tools\Automations\SetAutomationStateTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['automation', 'automations', 'workflow', 'trigger', 'automatically', 'whenever', 'drip', 'sequence', 'turn on', 'pause'];
    }
}
