<?php

namespace App\Library\Assistant\Agency\Operations;

use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\User;
use App\Models\Workspace;

/** "Show every client whose website is experiencing problems." */
final class WebsiteProblems extends AgencyOperation
{
    public function __construct(private readonly AgencySeoBoard $board)
    {
    }

    public function key(): string
    {
        return 'agency_website_problems';
    }

    public function title(): string
    {
        return 'Website problems';
    }

    public function description(): string
    {
        return 'Clients whose website is missing or has critical issues from its latest audit.';
    }

    public function read(Workspace $agency, User $actor, array $clients, array $args): array
    {
        $found = [];

        foreach (ClientOverview::rowsFor($this->board->rows($agency), $clients) as $row) {
            $problems = array_values(array_filter($row['actions'], fn (array $a): bool => in_array($a['key'], ['publish_website', 'fix_audit'], true)));

            if ($problems !== []) {
                $found[] = ['client' => $row['business']->uid, 'name' => (string) $row['business']->name, 'problem' => implode('; ', array_column($problems, 'text'))];
            }
        }

        return [
            'message' => $found === [] ? 'No client website problems are recorded.' : count($found) . ' ' . (count($found) === 1 ? 'client has' : 'clients have') . ' a website problem.',
            'clients' => $found,
            'columns' => ['name' => 'Client', 'problem' => 'Problem'],
        ];
    }
}
