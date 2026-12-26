<?php

namespace App\Library\Assistant\Insights;

use App\Library\Assistant\AssistantContext;

/** Business Intelligence plugs in here (tag self::TAG). A provider must authorize what it returns for this context. */
interface InsightProvider
{
    public const TAG = 'assistant.insight_providers';

    /** @return array<int, Insight> */
    public function insights(AssistantContext $context): array;
}
