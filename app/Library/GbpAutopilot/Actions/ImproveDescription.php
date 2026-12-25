<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\GbpAutopilot\ChangeRequests;
use App\Library\GbpAutopilot\ServiceDescriptions;
use App\Models\User;
use App\Models\Workspace;

/** One client's description, through the same approval queue as every other profile change. */
final class ImproveDescription implements GbpAction
{
    use Clients;

    public function name(): string
    {
        return 'gbp_improve_description';
    }

    public function description(): string
    {
        return 'Write one client\'s Google description from its own recorded facts and queue it for approval.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'required' => ['client'], 'properties' => ['client' => ['type' => 'string']]];
    }

    public function prepares(): bool
    {
        return true;
    }

    public function run(User $actor, Workspace $agency, array $arguments): array
    {
        $business = $this->client($agency, $arguments['client'] ?? null);
        if (ServiceDescriptions::profile(app(ClientFacts::class)->gather($business)) === null) {
            throw new ExecutionRefused('Record this business\'s services and town first.');
        }
        $task = app(ChangeRequests::class)->request($actor, $agency, $business, 'gbp_description', (string) ServiceDescriptions::profile(app(ClientFacts::class)->gather($business)));

        return ['message' => 'Waiting for approval. Google has not been changed.',
            'clients' => [['client' => $business->uid, 'name' => $business->name, 'task' => $task->uid,
                'before' => $task->current_value['v'] ?? null, 'after' => $task->proposed_value['v'] ?? null]]];
    }
}
