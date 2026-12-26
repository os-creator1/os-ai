<?php

namespace App\Library\Assistant\Modules;

final class CoreTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'core';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\BusinessSnapshotTool::class,
            \App\Library\Assistant\Tools\RecentWorkTool::class,
            \App\Library\Assistant\Tools\OpenPageTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\RememberTool::class,
        ];
    }

    public function keywords(): array
    {
        return [];
    }
}
