<?php

declare(strict_types=1);

namespace App\Library\Insights\Assistant;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Insights\Insight;
use App\Library\Assistant\Insights\InsightProvider;
use App\Library\Growth\GrowthViewer;
use App\Library\Insights\InsightFeed;
use App\Library\Workspace\LocationAccessGuard;

/**
 * Business Intelligence behind the AI engine's InsightProvider contract
 * (docs/ai/GROVE-AI-CONTRACT.md §8). It only reads the ranked feed; it names
 * no action tool, so nothing here can prepare or execute anything.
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

    /** @return array<int, Insight> */
    public function insights(AssistantContext $context, int $limit = 5): array
    {
        if (! config('business_insights.enabled', false) || ! $context->entitled('ai_coo_basic') || ! $context->can('business_advisor')) {
            return [];
        }

        $viewer = GrowthViewer::resolve($this->locations, (int) $context->user->id, $context->business);
        $top = $this->feed->top($context->business, $viewer, (string) $context->workspace->uid, $limit);

        return array_map(fn (array $i) => new Insight(
            (string) $i['id'],
            (string) $i['title'],
            (string) $i['headline'],
            (string) $i['severity'],
            url: $i['detail_url'],
        ), $top['insights']);
    }
}
