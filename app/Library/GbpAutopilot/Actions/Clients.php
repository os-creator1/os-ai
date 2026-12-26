<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\AgencySeo\ExecutionRefused;
use App\Library\GbpAutopilot\SelfManaged;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\Business;
use App\Models\Workspace;

/** Resolves the clients an action may touch: only this agency's current ones. */
trait Clients
{
    /** @return list<Business> the named client, or all of them */
    private function clients(Workspace $agency, mixed $uid = null): array
    {
        $businesses = $this->managedBusinesses($agency);
        if (! is_string($uid) || $uid === '') {
            return $businesses;
        }
        foreach ($businesses as $business) {
            if ($business->uid === $uid) {
                return [$business];
            }
        }

        throw new ExecutionRefused('That client is not managed by your agency.');
    }

    /** @return list<Business> the agency's clients, plus this workspace's own businesses that run themselves */
    private function managedBusinesses(Workspace $agency): array
    {
        $own = app(SelfManaged::class)->businesses($agency)->all();
        $clients = app(AgencyClientRelationshipManager::class)->agencyWorkspaceHasManagementEligibility($agency)
            ? app(AgencySeoBoard::class)->businesses($agency) : [];

        return array_values(collect($clients)->merge($own)->unique('id')->all());
    }

    private function client(Workspace $agency, mixed $uid): Business
    {
        if (! is_string($uid) || $uid === '') {
            throw new ExecutionRefused('Say which client.');
        }

        return $this->clients($agency, $uid)[0];
    }
}
