<?php

namespace App\Library\Assistant\Modules;

final class BusinessTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'business';
    }

    public function reads(): array
    {
        return [\App\Library\Assistant\Tools\Team\PlanStatusTool::class];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\Business\UpdateBusinessDetailsTool::class,
            \App\Library\Assistant\Tools\Business\UpdateOpeningHoursTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['business', 'hours', 'open', 'close', 'closed', 'timezone', 'description', 'website url', 'profile', 'connect', 'settings', 'gmail', 'google', 'stripe'];
    }
}
