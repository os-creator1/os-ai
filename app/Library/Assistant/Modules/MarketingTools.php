<?php

namespace App\Library\Assistant\Modules;

final class MarketingTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'marketing';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\Marketing\AudiencePreviewTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\Marketing\DraftNewsletterTool::class,
            \App\Library\Assistant\Tools\Marketing\SendNewsletterTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['newsletter', 'campaign', 'marketing', 'email', 'audience', 'subscribers', 'send', 'schedule'];
    }
}
