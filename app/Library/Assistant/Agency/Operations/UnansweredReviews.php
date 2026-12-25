<?php

namespace App\Library\Assistant\Agency\Operations;

use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\Assistant\Gbp\GbpActions;
use App\Models\User;
use App\Models\Workspace;

/** "Which clients have unanswered reviews?" answered by the Google Business Profile catalogue. */
final class UnansweredReviews extends AgencyOperation
{
    public function __construct(private readonly GbpActions $gbp)
    {
    }

    public function key(): string
    {
        return 'agency_unanswered_reviews';
    }

    public function title(): string
    {
        return 'Unanswered reviews';
    }

    public function description(): string
    {
        return 'Which clients have Google reviews without a reply.';
    }

    public function module(): string
    {
        return 'gbp';
    }

    public function available(Workspace $agency): bool
    {
        return $this->gbp->has('gbp_unanswered_reviews');
    }

    public function read(Workspace $agency, User $actor, array $clients, array $args): array
    {
        $result = $this->gbp->run($actor, $agency, 'gbp_unanswered_reviews', []);
        $mine = array_flip(array_map(fn ($b): string => (string) $b->uid, $clients));

        return [
            'message' => (string) ($result['message'] ?? ''),
            'clients' => array_values(array_filter((array) ($result['clients'] ?? []), fn (array $row): bool => isset($mine[(string) ($row['client'] ?? '')]))),
        ];
    }
}
