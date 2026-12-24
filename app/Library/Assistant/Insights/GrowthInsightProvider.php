<?php

namespace App\Library\Assistant\Insights;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantToolRegistry;

/** The default: the existing Growth recommendations, exactly as the assistant's reader reports them. */
final class GrowthInsightProvider implements InsightProvider
{
    public function insights(AssistantContext $context): array
    {
        $tool = app(AssistantToolRegistry::class)->read('growth_recommendations');

        if ($tool === null || ! $tool->available($context)) {
            return [];
        }

        $result = $tool->read($context, []);
        $insights = [];

        foreach ((array) ($result->data['top'] ?? []) as $i => $item) {
            $insights[] = new Insight(
                'growth:' . hash('sha256', (string) $item['title']),
                (string) $item['title'],
                (string) ($item['headline'] ?? ''),
                ! empty($item['is_primary']) ? 'priority' : 'info',
                url: $result->links[$i]['url'] ?? null,
            );
        }

        return $insights;
    }
}
