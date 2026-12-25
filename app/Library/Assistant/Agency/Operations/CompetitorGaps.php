<?php

namespace App\Library\Assistant\Agency\Operations;

use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\Assistant\Gbp\GbpActions;
use App\Models\User;
use App\Models\Workspace;

final class CompetitorGaps extends AgencyOperation
{
    public function __construct(private readonly GbpActions $gbp)
    {
    }

    public function key(): string
    {
        return 'agency_competitor_gaps';
    }

    public function title(): string
    {
        return 'Where competitors are ahead';
    }

    public function description(): string
    {
        return 'Where nearby competitors are ahead of one client, from the last map scans.';
    }

    public function module(): string
    {
        return 'gbp';
    }

    public function available(Workspace $agency): bool
    {
        return $this->gbp->has('gbp_competitor_gaps');
    }

    public function rules(): array
    {
        return ['client' => ['required', 'string', 'max:64']];
    }

    public function read(Workspace $agency, User $actor, array $clients, array $args): array
    {
        $result = $this->gbp->run($actor, $agency, 'gbp_competitor_gaps', ['client' => (string) $clients[0]->uid]);
        $gaps = (array) (($result['clients'][0]['gaps'] ?? []));

        return [
            'message' => (string) ($result['message'] ?? ''),
            'clients' => array_map(fn ($gap): array => ['name' => (string) $clients[0]->name, 'gap' => (string) (is_string($gap) ? $gap : json_encode($gap))], $gaps),
            'columns' => ['name' => 'Client', 'gap' => 'Gap'],
        ];
    }
}
