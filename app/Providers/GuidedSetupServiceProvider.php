<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/** Wiring for guided setup that depends on other modules being present. */
class GuidedSetupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app['router']->pushMiddlewareToGroup('web', \App\Http\Middleware\GuidedSetupReturn::class);

        // Daily Search Console / Analytics read for businesses that connected their own. Agency clients are already
        // read by the agency's own refresh.
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function ($schedule): void {
            $schedule->call(fn () => app(\App\Library\GuidedSetup\Connections\SelfServeGoogleSync::class)->run())
                ->dailyAt('03:40')->name('guided-setup:google-sync')->withoutOverlapping();
        });
    }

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

        // AI Home (PR #891): our panel takes the place of the plain setup checklist while a setup is unfinished.
        if (config('guided_setup.enabled') && interface_exists(\App\Library\AiWorkspace\OnboardingPanelProvider::class)) {
            $this->app->tag([\App\Library\GuidedSetup\Integration\AiHomeSetupPanel::class], \App\Library\AiWorkspace\OnboardingPanelProvider::TAG);
        }
    }
}
