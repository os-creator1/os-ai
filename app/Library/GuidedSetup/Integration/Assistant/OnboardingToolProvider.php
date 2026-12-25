<?php

namespace App\Library\GuidedSetup\Integration\Assistant;

use App\Library\Assistant\Modules\AssistantToolProvider;

final class OnboardingToolProvider implements AssistantToolProvider
{
    public function module(): string
    {
        return 'onboarding';
    }

    public function reads(): array
    {
        return [SetupStatusTool::class];
    }

    public function actions(): array
    {
        return [];
    }

    public function keywords(): array
    {
        return ['setup', 'set up', 'onboarding', 'getting started', 'connect'];
    }
}
