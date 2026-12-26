<?php

namespace App\Providers;

use App\Library\Insights\Assistant\BusinessInsightProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Plugs Business Intelligence into the AI engine once the engine's insight
 * contract is present. The engine's default provider reports the same Growth
 * recommendations, so while the flag is on ours takes its place rather than
 * listing every finding twice. With the flag off the default is untouched.
 */
class BusinessInsightsServiceProvider extends ServiceProvider
{
    private const DEFAULT_PROVIDER = 'App\\Library\\Assistant\\Insights\\GrowthInsightProvider';

    private const TOOL_PROVIDERS = 'App\\Library\\Assistant\\Modules\\AssistantToolProvider';

    public function register(): void
    {
        // Our own capabilities, through the engine's extension tag, only while the flag is on.
        if (interface_exists(self::TOOL_PROVIDERS)) {
            // Each capability answers "not available" while the insights flag is off.
            $this->app->tag([\App\Library\Insights\Assistant\InsightTools::class], self::TOOL_PROVIDERS::TAG);
        }

        if (! class_exists(self::DEFAULT_PROVIDER)) {
            return;
        }

        $this->app->bind(self::DEFAULT_PROVIDER, function ($app) {
            $default = self::DEFAULT_PROVIDER;

            return config('business_insights.enabled', false) ? $app->make(BusinessInsightProvider::class) : new $default();
        });
    }
}
