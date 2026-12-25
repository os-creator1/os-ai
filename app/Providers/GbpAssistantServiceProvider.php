<?php

namespace App\Providers;

use App\Events\GoogleBusinessProfile\GoogleBusinessProfileConnectionRevoked;
use App\Events\GoogleBusinessProfile\GoogleBusinessProfileDisconnected;
use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\GbpAutopilot\Grove\BulkDescriptionOperation;
use App\Library\GbpAutopilot\Grove\BulkHolidayHoursOperation;
use App\Library\GbpAutopilot\Grove\BulkMonthOperation;
use App\Library\Assistant\Modules\AssistantToolProvider;
use App\Library\GbpAutopilot\ProfileHistory;
use App\Library\GbpAutopilot\Grove\GbpToolProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Adds the Google tools to the shared assistant when it is installed; does nothing without it. */
class GbpAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (interface_exists(AssistantToolProvider::class)) {
            $this->app->tag([GbpToolProvider::class], AssistantToolProvider::TAG);
        }
        if (class_exists(AgencyOperation::class)) {
            $this->app->tag([BulkMonthOperation::class, BulkDescriptionOperation::class, BulkHolidayHoursOperation::class], AgencyOperation::TAG);
        }
    }

    public function boot(): void
    {
        // Google's terms: stored content goes when access to it ends.
        Event::listen(GoogleBusinessProfileDisconnected::class, fn (GoogleBusinessProfileDisconnected $e) => app(ProfileHistory::class)->forget($e->businessId));
        Event::listen(GoogleBusinessProfileConnectionRevoked::class, fn (GoogleBusinessProfileConnectionRevoked $e) => app(ProfileHistory::class)->forget($e->businessId));
    }
}
