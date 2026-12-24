<?php

namespace App\Library\GuidedSetup\Integration\Assistant;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Insights\Insight;
use App\Library\Assistant\Insights\InsightProvider;
use App\Library\GuidedSetup\Integration\SetupInsights;

/**
 * "Finish setting up" as a recommendation in Grove's InsightProvider contract. Scoped to this Business and this
 * person's own setup; read only. Loaded only when that contract exists (see GuidedSetupServiceProvider).
 */
final class OnboardingInsightProvider implements InsightProvider
{
    public function __construct(private readonly SetupInsights $insights)
    {
    }

    public function insights(AssistantContext $context): array
    {
        return array_map(
            fn (array $i): Insight => new Insight($i['id'], $i['title'], $i['detail'], $i['severity'], url: $i['url']),
            $this->insights->for($context->business, (int) $context->user->id),
        );
    }
}
