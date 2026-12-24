<?php

namespace App\Library\Assistant\Modules;

final class AgencyTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'agency';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\Agency\AgencyClientsTool::class,
        ];
    }

    public function actions(): array
    {
        return [];
    }

    public function keywords(): array
    {
        return ['client', 'clients', 'agency', 'account', 'accounts'];
    }
}
