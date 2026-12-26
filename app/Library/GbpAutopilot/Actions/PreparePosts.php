<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientRefresher;
use App\Library\AgencySeo\Content\ContentCalendar;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Permissions;
use App\Library\GbpAutopilot\GbpSettings;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;

/** "Prepare a Google post for every approved client this Friday." */
final class PreparePosts implements GbpAction
{
    use Clients;

    public function name(): string
    {
        return 'gbp_prepare_posts';
    }

    public function description(): string
    {
        return 'Write a Google post for a date, for one client or every client not in Manual mode, and put each in the approval queue.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'required' => ['date'], 'properties' => [
            'date' => ['type' => 'string', 'format' => 'date', 'description' => 'When the post should go out, within 30 days.'],
            'client' => ['type' => 'string', 'description' => 'Client uid; omit for all.'],
        ]];
    }

    public function prepares(): bool
    {
        return true;
    }

    public function run(User $actor, Workspace $agency, array $arguments): array
    {
        $on = (string) ($arguments['date'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) !== 1) {
            throw new ExecutionRefused('Give the date as year-month-day.');
        }
        $date = Carbon::parse($on)->startOfDay();
        if ($date->lt(today()) || $date->gt(today()->addDays(30))) {
            throw new ExecutionRefused('Choose a date from today to 30 days ahead.');
        }
        $context = app(AgencySeoContext::class);
        $refresher = app(ClientRefresher::class);
        $clients = [];
        $prepared = 0;
        foreach ($this->clients($agency, $arguments['client'] ?? null) as $business) {
            $link = $context->relationship((int) $agency->id, $business);
            $skip = match (true) {
                $link === null => 'not linked',
                GbpSettings::mode((int) $agency->id, (int) $business->id) === GbpSettings::MANUAL => 'in Manual mode',
                $context->paused((int) $agency->id, (int) $business->id) => 'paused',
                $context->decision((int) $agency->id, (int) $business->id, 'gbp_post') === Permissions::DISABLED => 'Google posts are switched off',
                default => null,
            };
            $content = $skip === null ? app(ContentCalendar::class)->postOn($agency, $business, (int) $link->id, $date) : null;
            if ($content !== null) {
                $refresher->sync($link, $business, $refresher->drafts($link, $business));
                $prepared++;
            }
            $clients[] = ['client' => $business->uid, 'name' => $business->name, 'prepared' => $content !== null,
                'note' => $content !== null ? 'Waiting for approval' : ($skip ?? 'needs a recorded service and town, or new wording')];
        }

        return ['message' => $prepared.' '.($prepared === 1 ? 'post is' : 'posts are').' waiting for your approval. Nothing has been sent to Google.', 'clients' => $clients];
    }
}
