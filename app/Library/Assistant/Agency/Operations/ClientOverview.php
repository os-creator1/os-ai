<?php

namespace App\Library\Assistant\Agency\Operations;

use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\User;
use App\Models\Workspace;

/** "Which clients need attention?" from the agency's existing SEO board. */
final class ClientOverview extends AgencyOperation
{
    public function __construct(private readonly AgencySeoBoard $board)
    {
    }

    public function key(): string
    {
        return 'agency_client_overview';
    }

    public function title(): string
    {
        return 'Clients needing attention';
    }

    public function description(): string
    {
        return 'Every client with what most needs doing for them, most urgent first.';
    }

    public function read(Workspace $agency, User $actor, array $clients, array $args): array
    {
        $rows = [];

        foreach (self::rowsFor($this->board->rows($agency), $clients) as $row) {
            $rows[] = ['client' => $row['business']->uid, 'name' => (string) $row['business']->name, 'count' => count($row['actions']), 'next' => (string) ($row['actions'][0]['text'] ?? 'Nothing outstanding')];
        }

        $needing = count(array_filter($rows, fn (array $r): bool => $r['count'] > 0));

        return ['message' => $needing . ' of ' . count($rows) . ' clients have something outstanding.', 'clients' => $rows, 'columns' => ['name' => 'Client', 'next' => 'Next step', 'count' => 'Open items']];
    }

    /** The board rows for exactly the requested clients, in the board's order. */
    public static function rowsFor(array $rows, array $clients): array
    {
        $ids = array_flip(array_map(fn ($b): int => (int) $b->id, $clients));

        return array_values(array_filter($rows, fn (array $row): bool => isset($ids[(int) $row['business']->id])));
    }
}
