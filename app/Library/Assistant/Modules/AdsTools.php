<?php

namespace App\Library\Assistant\Modules;

final class AdsTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'ads';
    }

    public function reads(): array
    {
        return [\App\Library\Assistant\Tools\Ads\AdsPerformanceTool::class];
    }

    public function actions(): array
    {
        return [\App\Library\Assistant\Tools\Ads\SetAdCampaignTool::class];
    }

    public function keywords(): array
    {
        return ['ad', 'ads', 'advert', 'campaign', 'spend', 'spending', 'budget', 'conversion', 'cost per lead', 'facebook', 'instagram', 'meta', 'google ads'];
    }
}
