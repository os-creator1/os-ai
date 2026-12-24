<?php

namespace App\Providers;

use App\Library\Assistant\Modules\AssistantToolProvider;
use App\Library\GbpAutopilot\Grove\GbpToolProvider;
use Illuminate\Support\ServiceProvider;

/** Adds the Google tools to the shared assistant when it is installed; does nothing without it. */
class GbpAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (interface_exists(AssistantToolProvider::class)) {
            $this->app->tag([GbpToolProvider::class], AssistantToolProvider::TAG);
        }
    }
}
