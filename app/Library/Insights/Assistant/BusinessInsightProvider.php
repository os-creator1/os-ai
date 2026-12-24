<?php

declare(strict_types=1);

namespace App\Library\Insights\Assistant;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Insights\Insight;
use App\Library\Assistant\Insights\InsightProvider;
use App\Library\Assistant\AssistantToolRegistry;
use App\Library\Growth\GrowthViewer;
use App\Library\Insights\InsightFeed;
use App\Library\Workspace\LocationAccessGuard;

/**
 * Business Intelligence behind the AI engine's InsightProvider contract
 * (docs/ai/GROVE-AI-CONTRACT.md §8). Where the engine has a capability this
 * actor may use, the recommendation names it so it can be PREPARED from a
 * preview; nothing is ever executed by recommending it.
 *
 * Loaded only when that contract exists — see BusinessInsightsServiceProvider.
 */
final class BusinessInsightProvider implements InsightProvider
{
    public function __construct(
        private readonly InsightFeed $feed,
        private readonly LocationAccessGuard $locations,
    ) {
    }

    private const LIMIT = 5;

    /** @return array<int, Insight> */
    public function insights(AssistantContext $context): array
    {
        if (! config('business_insights.enabled', false) || ! $context->entitled('ai_coo_basic') || ! $context->can('business_advisor')) {
            return [];
        }

        $viewer = GrowthViewer::resolve($this->locations, (int) $context->user->id, $context->business);
        $top = $this->feed->top($context->business, $viewer, (string) $context->workspace->uid, self::LIMIT);
        $available = app(AssistantToolRegistry::class)->availableActions($context);

        return array_map(function (array $i) use ($available) {
            $proposal = $i['action']['proposal'];
            $usable = $proposal !== null && isset($available[$proposal['tool']]);

            return new Insight(
                (string) $i['id'],
                (string) $i['title'],
                (string) $i['headline'],
                (string) $i['severity'],
                actionTool: $usable ? $proposal['tool'] : null,
                actionArgs: $usable ? $proposal['args'] : [],
                url: $i['detail_url'],
            );
        }, $top['insights']);
    }
}
