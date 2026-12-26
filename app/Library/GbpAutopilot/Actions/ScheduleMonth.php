<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientRefresher;
use App\Library\AgencySeo\Content\ContentCalendar;
use App\Library\AgencySeo\ExecutionRefused;
use App\Models\User;
use App\Models\Workspace;

/** "Schedule next month's posts." */
final class ScheduleMonth implements GbpAction
{
    use Clients;

    public function name(): string
    {
        return 'gbp_schedule_month';
    }

    public function description(): string
    {
        return 'Fill one client\'s Google post calendar for the next 30 days and put the drafts in the approval queue.';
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
        $link = app(AgencySeoContext::class)->relationship((int) $agency->id, $business) ?? throw new ExecutionRefused('That client is not linked.');
        $planned = app(ContentCalendar::class)->prepare($agency, $business, (int) $link->id, true);
        $refresher = app(ClientRefresher::class);
        $refresher->sync($link, $business, $refresher->drafts($link, $business));

        return ['message' => $planned === 0 ? 'The next 30 days are already planned.' : $planned.' drafts are waiting for approval.',
            'clients' => [['client' => $business->uid, 'name' => $business->name, 'planned' => $planned]]];
    }
}
