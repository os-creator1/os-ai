<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\GbpAutopilot\ChangeRequests;
use App\Models\User;
use App\Models\Workspace;

/** One client's holiday hours, through the same approval queue as every other profile change. */
final class SetHolidayHours implements GbpAction
{
    use Clients;

    public function name(): string
    {
        return 'gbp_set_holiday_hours';
    }

    public function description(): string
    {
        return 'Prepare holiday or special opening hours for one client. It waits for approval before Google is changed.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'required' => ['client'], 'properties' => ['client' => ['type' => 'string'], 'dates' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['date'],
            'properties' => ['date' => ['type' => 'string', 'format' => 'date'], 'closed' => ['type' => 'boolean'], 'open' => ['type' => 'string'], 'close' => ['type' => 'string']]]]]];
    }

    public function prepares(): bool
    {
        return true;
    }

    public function run(User $actor, Workspace $agency, array $arguments): array
    {
        $business = $this->client($agency, $arguments['client'] ?? null);
        $task = app(ChangeRequests::class)->request($actor, $agency, $business, 'special_hours', (array) ($arguments['dates'] ?? []));

        return ['message' => 'Waiting for approval. Google has not been changed.',
            'clients' => [['client' => $business->uid, 'name' => $business->name, 'task' => $task->uid,
                'before' => $task->current_value['v'] ?? null, 'after' => $task->proposed_value['v'] ?? null]]];
    }
}
