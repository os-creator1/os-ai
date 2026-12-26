<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\GbpAutopilot\Insights;
use App\Models\User;
use App\Models\Workspace;

/** "Show me what competitors are doing better." From stored scans only; it never buys a new one. */
final class CompetitorGaps implements GbpAction
{
    use Clients;

    public function name(): string
    {
        return 'gbp_competitor_gaps';
    }

    public function description(): string
    {
        return 'Say where nearby competitors are ahead of a client, from the last map scans.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'required' => ['client'], 'properties' => ['client' => ['type' => 'string', 'description' => 'Client uid.']]];
    }

    public function prepares(): bool
    {
        return false;
    }

    public function run(User $actor, Workspace $agency, array $arguments): array
    {
        $business = $this->client($agency, $arguments['client'] ?? null);
        $found = app(Insights::class)->competitors($agency, $business);
        if (! $found['scanned']) {
            return ['message' => 'There is no recent map scan for '.$business->name.', so there is nothing to compare yet. A scan has a cost and is started on the Rankings screen.', 'clients' => []];
        }

        return ['message' => $found['gaps'] === [] ? 'No clear gap was found for '.$business->name.' in the last scans.' : implode(' ', $found['gaps']),
            'clients' => [['client' => $business->uid, 'name' => $business->name, 'gaps' => $found['gaps'], 'weak_areas' => $found['weak'],
                'new_competitors' => $found['new']]]];
    }
}
