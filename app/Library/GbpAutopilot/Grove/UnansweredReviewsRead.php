<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\GbpAutopilot\Actions\UnansweredReviews;
use App\Models\Workspace;

final class UnansweredReviewsRead extends GbpRead
{
    protected const KEY = 'gbp_unanswered_reviews';

    protected const TITLE = 'Unanswered Google reviews';

    public function description(): string
    {
        return 'Which managed businesses have Google reviews waiting for a reply (counts only). No args.';
    }

    protected function answer(AssistantContext $context, Workspace $manager, array $args): ToolResult
    {
        $result = app(UnansweredReviews::class)->run($context->user, $manager, []);
        $clients = array_map(fn (array $c): array => ['name' => $c['name'], 'unanswered' => $c['unanswered'],
            'three_stars_or_less' => $c['three_stars_or_less']], $result['clients']);

        return new ToolResult($this->key(), ['clients' => array_slice($clients, 0, 30), 'total' => count($clients)],
            array_map(fn (array $c): array => ['label' => $c['name'], 'value' => $c['unanswered'].' waiting'], array_slice($clients, 0, 10)),
            $this->link($manager), ['As of the last time each profile was read.']);
    }
}
