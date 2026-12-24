<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/** Wiring for guided setup that depends on other modules being present. */
class GuidedSetupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Grove AI (docs/ai/GROVE-AI-CONTRACT.md §3). Tagged only once that contract is in this codebase: the
        // provider class is never autoloaded before then.
        if (config('guided_setup.enabled') && interface_exists(\App\Library\Assistant\Modules\AssistantToolProvider::class)) {
            $this->app->tag(
                [\App\Library\GuidedSetup\Integration\Assistant\OnboardingToolProvider::class],
                \App\Library\Assistant\Modules\AssistantToolProvider::TAG,
            );
        }

        if (config('guided_setup.enabled') && interface_exists(\App\Library\Assistant\Insights\InsightProvider::class)) {
            $this->app->tag(
                [\App\Library\GuidedSetup\Integration\Assistant\OnboardingInsightProvider::class],
                \App\Library\Assistant\Insights\InsightProvider::TAG,
            );
        }
    }
}
