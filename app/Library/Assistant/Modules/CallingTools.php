<?php

namespace App\Library\Assistant\Modules;

final class CallingTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'calling';
    }

    public function reads(): array
    {
        return [\App\Library\Assistant\Tools\Calling\CallHistoryTool::class];
    }

    public function actions(): array
    {
        return [];
    }

    public function keywords(): array
    {
        return ['call', 'calls', 'called', 'phone', 'missed', 'voicemail', 'callback', 'call back', 'dial', 'ring'];
    }
}
