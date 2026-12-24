<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\GbpAutopilot\ChangeRequests;
use App\Library\GbpAutopilot\ServiceDescriptions;
use App\Models\User;
use App\Models\Workspace;

/** "Prepare improved service descriptions for my profile." Written from recorded facts, then approved by a person. */
final class DraftServiceDescriptions implements GbpAction
{
    use Clients;

    public function name(): string
    {
        return 'gbp_draft_service_descriptions';
    }

    public function description(): string
    {
        return 'Draft a description for each recorded service of one client and put the set in the approval queue.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'required' => ['client'], 'properties' => ['client' => ['type' => 'string', 'description' => 'Client uid.']]];
    }

    public function prepares(): bool
    {
        return true;
    }

    public function run(User $actor, Workspace $agency, array $arguments): array
    {
        $business = $this->client($agency, $arguments['client'] ?? null);
        $rows = ServiceDescriptions::draft(app(ClientFacts::class)->gather($business));
        if ($rows === []) {
            throw new ExecutionRefused('Record this business\'s services and town first.');
        }
        $task = app(ChangeRequests::class)->request($actor, $agency, $business, 'service_descriptions', $rows);

        return ['message' => count($rows).' service descriptions for '.$business->name.' are waiting for approval. Google has not been changed.',
            'clients' => [['client' => $business->uid, 'name' => $business->name, 'task' => $task->uid, 'after' => $task->proposed_value['v'] ?? null]]];
    }
}
