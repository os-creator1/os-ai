<?php

namespace App\Library\Assistant\Modules;

final class AnalyticsTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'analytics';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\Analytics\BusinessPerformanceTool::class,
            \App\Library\Assistant\Tools\GrowthRecommendationsTool::class,
            \App\Library\Assistant\Tools\SeoStatusTool::class,
            \App\Library\Assistant\Tools\AdsStatusTool::class,
        ];
    }

    public function actions(): array
    {
        return [];
    }

    public function keywords(): array
    {
        return ['grow', 'recommend', 'seo', 'ads', 'advertising', 'performance', 'traffic', 'report', 'analytics', 'how many', 'improve', 'why'];
    }
}
