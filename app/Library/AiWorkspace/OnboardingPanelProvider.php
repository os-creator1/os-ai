<?php

namespace App\Library\AiWorkspace;

use App\Library\Assistant\AssistantContext;

/**
 * The seam the onboarding experience (Session 4) plugs into on AI Home. Tag an
 * implementation `ai_workspace.onboarding_panels`; the first one that returns a panel wins.
 * With none, AI Home shows the existing setup checklist Classic Home already uses.
 */
interface OnboardingPanelProvider
{
    public const TAG = 'ai_workspace.onboarding_panels';

    /**
     * Null when this person has nothing left to set up here (or may not do the setup).
     * `view` is a Blade view rendered in the panel's place; `data` is what it receives.
     *
     * @return array{view: string, data: array<string, mixed>}|null
     */
    public function panel(AssistantContext $context): ?array;
}
