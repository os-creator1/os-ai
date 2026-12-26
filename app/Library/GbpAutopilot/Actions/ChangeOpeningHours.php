<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\GbpAutopilot\ChangeRequests;
use App\Models\User;
use App\Models\Workspace;

/** "Change my Saturday opening hours." */
final class ChangeOpeningHours implements GbpAction
{
    use Clients;

    public function name(): string
    {
        return 'gbp_change_hours';
    }

    public function description(): string
    {
        return 'Prepare new opening hours for the named weekdays of one client. It waits for approval before Google is changed.';
    }

    public function parameters(): array
    {
        $periods = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['open', 'close'],
            'properties' => ['open' => ['type' => 'string'], 'close' => ['type' => 'string']]]];

        return ['type' => 'object', 'required' => ['client', 'days'], 'properties' => [
            'client' => ['type' => 'string', 'description' => 'Client uid.'],
            'days' => ['type' => 'object', 'description' => 'Weekday name to 24-hour periods; an empty list means closed.',
                'properties' => array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], $periods)],
        ]];
    }

    public function prepares(): bool
    {
        return true;
    }

    public function run(User $actor, Workspace $agency, array $arguments): array
    {
        $business = $this->client($agency, $arguments['client'] ?? null);
        $task = app(ChangeRequests::class)->request($actor, $agency, $business, 'hours', (array) ($arguments['days'] ?? []));

        return ['message' => 'The new hours for '.$business->name.' are waiting for approval. Google has not been changed.',
            'clients' => [['client' => $business->uid, 'name' => $business->name, 'task' => $task->uid,
                'before' => $task->current_value['v'] ?? null, 'after' => $task->proposed_value['v'] ?? null]]];
    }
}
