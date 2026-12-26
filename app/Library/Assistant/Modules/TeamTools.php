<?php

namespace App\Library\Assistant\Modules;

final class TeamTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'team';
    }

    public function reads(): array
    {
        return [\App\Library\Assistant\Tools\Team\TeamTool::class];
    }

    public function actions(): array
    {
        return [\App\Library\Assistant\Tools\Team\InviteTeamMemberTool::class];
    }

    public function keywords(): array
    {
        return ['team', 'staff', 'member', 'employee', 'role', 'permission', 'access', 'invite'];
    }
}
