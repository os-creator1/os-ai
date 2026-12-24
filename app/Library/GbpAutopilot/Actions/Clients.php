<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\AgencySeo\ExecutionRefused;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\Business;
use App\Models\Workspace;

/** Resolves the clients an action may touch: only this agency's current ones. */
trait Clients
{
    /** @return list<Business> the named client, or all of them */
    private function clients(Workspace $agency, mixed $uid = null): array
    {
        $board = app(AgencySeoBoard::class);
        if (! is_string($uid) || $uid === '') {
            return $board->businesses($agency);
        }

        return [$board->business($agency, $uid) ?? throw new ExecutionRefused('That client is not managed by your agency.')];
    }

    private function client(Workspace $agency, mixed $uid): Business
    {
        if (! is_string($uid) || $uid === '') {
            throw new ExecutionRefused('Say which client.');
        }

        return $this->clients($agency, $uid)[0];
    }
}
