<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Workspace;

/** "Which clients have unanswered reviews?" Counts only: review text and reviewer details are not returned. */
final class UnansweredReviews implements GbpAction
{
    use Clients;

    public function name(): string
    {
        return 'gbp_unanswered_reviews';
    }

    public function description(): string
    {
        return 'List clients whose Google reviews are waiting for a reply.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass];
    }

    public function prepares(): bool
    {
        return false;
    }

    public function run(User $actor, Workspace $agency, array $arguments): array
    {
        $businesses = collect($this->clients($agency))->keyBy('id');
        $rows = GbpPublishItem::query()->whereIn('business_id', $businesses->keys()->all() ?: [0])
            ->where('kind', GbpPublishItem::KIND_REVIEW_REPLY)->where('status', GbpPublishItem::STATUS_DRAFT)->get(['business_id', 'review_rating'])
            ->groupBy('business_id');
        $clients = $rows->map(fn ($items, $id): array => ['client' => $businesses[$id]->uid, 'name' => $businesses[$id]->name,
            'unanswered' => $items->count(), 'three_stars_or_less' => $items->where('review_rating', '<=', 3)->count()])
            ->sortByDesc(fn (array $c): array => [$c['three_stars_or_less'], $c['unanswered']])->values()->all();

        return ['message' => $clients === [] ? 'No review is waiting for a reply, as of the last time each profile was read.'
            : count($clients).' '.(count($clients) === 1 ? 'client has' : 'clients have').' reviews waiting for a reply.', 'clients' => $clients];
    }
}
