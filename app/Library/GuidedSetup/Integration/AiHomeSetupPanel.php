<?php

namespace App\Library\GuidedSetup\Integration;

use App\Library\AiWorkspace\OnboardingPanelProvider;
use App\Library\Assistant\AssistantContext;
use App\Library\GuidedSetup\SetupStatus;

/** AI Home's setup panel: resume the unfinished guided setup. Null leaves AI Home's own checklist in place. */
final class AiHomeSetupPanel implements OnboardingPanelProvider
{
    public function __construct(private readonly SetupStatus $status)
    {
    }

    public function panel(AssistantContext $context): ?array
    {
        if ($context->viewingAsClient()) {
            return null;
        }

        $setup = $this->status->unfinished($context->user, $context->business);

        return $setup === null ? null : ['view' => 'customer.guided-setup._resume-card', 'data' => ['gs' => $setup]];
    }
}
