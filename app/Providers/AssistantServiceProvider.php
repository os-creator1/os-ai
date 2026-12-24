<?php

namespace App\Providers;

use App\Library\Assistant\AssistantToolRegistry;
use App\Library\Assistant\Insights\GrowthInsightProvider;
use App\Library\Assistant\Insights\InsightProvider;
use App\Library\Assistant\Modules;
use App\Library\Assistant\Owner\OwnerAction;
use App\Library\Assistant\Owner\OwnerActionRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Ask MotionGrove / Grove AI — the closed tool registry. A capability exists only if a module provider lists it; adding
 * one is a code change reviewed like any other, never something a customer, a record or the model can do. Another
 * module (or session) adds its own by tagging an AssistantToolProvider.
 */
class AssistantServiceProvider extends ServiceProvider
{
    private const MODULES = [
        Modules\CoreTools::class,
        Modules\ContactsTools::class,
        Modules\ConversationsTools::class,
        Modules\CrmTools::class,
        Modules\CalendarTools::class,
        Modules\AutomationsTools::class,
        Modules\MarketingTools::class,
        Modules\BusinessTools::class,
        Modules\MoneyTools::class,
        Modules\WebsiteTools::class,
        Modules\AnalyticsTools::class,
        Modules\AgencyTools::class,
    ];

    public function register(): void
    {
        $this->app->tag(self::MODULES, Modules\AssistantToolProvider::TAG);
        $this->app->tag([GrowthInsightProvider::class], InsightProvider::TAG);

        $this->app->tag([\App\Library\Assistant\Owner\Actions\SetAiRollout::class], OwnerAction::TAG);

        $this->app->tag([
            \App\Library\Assistant\Agency\Operations\ClientOverview::class,
            \App\Library\Assistant\Agency\Operations\WebsiteProblems::class,
            \App\Library\Assistant\Agency\Operations\UnansweredReviews::class,
            \App\Library\Assistant\Agency\Operations\PrepareContent::class,
            \App\Library\Assistant\Agency\Operations\PrepareGooglePosts::class,
            \App\Library\Assistant\Agency\Operations\GoogleOpeningHours::class,
            \App\Library\Assistant\Agency\Operations\GoogleServiceDescriptions::class,
            \App\Library\Assistant\Agency\Operations\CompetitorGaps::class,
        ], \App\Library\Assistant\Agency\AgencyOperation::TAG);

        $this->app->bind(\App\Library\Assistant\Agency\AgencyAssistant::class, fn ($app) => new \App\Library\Assistant\Agency\AgencyAssistant(
            $app->tagged(\App\Library\Assistant\Agency\AgencyOperation::TAG),
            $app->make(\App\Library\AgencySeo\AgencySeoContext::class),
            $app->make(\App\Library\LocalSeo\AgencySeoBoard::class),
            $app->make(\App\Library\Assistant\Rollout\Rollout::class),
        ));

        // The Owner app (#895) asks for an interpreter through its own interface, when that project is present.
        if (interface_exists(\App\Library\OwnerApp\Ai\OwnerIntentInterpreter::class)) {
            $this->app->bindIf(\App\Library\OwnerApp\Ai\OwnerIntentInterpreter::class, \App\Library\Assistant\Integration\OwnerAppInterpreter::class);
        }

        // Platform-owner actions live apart from the customer registry; the owner app tags its own.
        $this->app->singleton(OwnerActionRegistry::class, fn ($app): OwnerActionRegistry => new OwnerActionRegistry($app->tagged(OwnerAction::TAG)));

        $this->app->singleton(AssistantToolRegistry::class, function ($app): AssistantToolRegistry {
            $reads = [];
            $actions = [];
            $keywords = [];
            $disabled = (array) config('grove.disabled_modules', []);

            foreach ($app->tagged(Modules\AssistantToolProvider::TAG) as $provider) {
                if (in_array($provider->module(), $disabled, true)) {
                    continue;
                }

                $keywords[$provider->module()] = array_merge($keywords[$provider->module()] ?? [], $provider->keywords());

                foreach ($provider->reads() as $class) {
                    $reads[] = $app->make($class);
                }

                foreach ($provider->actions() as $class) {
                    $actions[] = $app->make($class);
                }
            }

            return new AssistantToolRegistry($reads, $actions, $keywords);
        });
    }
}
