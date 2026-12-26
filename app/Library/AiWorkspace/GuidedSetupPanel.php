<?php

namespace App\Library\AiWorkspace;

use App\Library\Assistant\AssistantContext;
use App\Library\GuidedSetup\Activation\ActivationChecklist;
use App\Models\GuidedSetupSession;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Guided setup (Session 4) on AI Home: the same checklist its own last screen builds, for this person's
 * open setup of this Business. It keeps no list of its own and writes nothing; every step, sign-in and
 * switch-on happens on guided setup's screens. With that module absent or off, this returns nothing.
 */
final class GuidedSetupPanel implements OnboardingPanelProvider
{
    public function panel(AssistantContext $context): ?array
    {
        if (! class_exists(ActivationChecklist::class) || ! config('guided_setup.enabled')
            || ! Route::has('customer.guided-setup.show') || $context->viewingAsClient()) {
            return null;
        }

        try {
            $session = GuidedSetupSession::query()
                ->where('business_id', $context->business->id)
                ->where('user_id', $context->user->id)
                ->whereNotIn('status', [GuidedSetupSession::ABANDONED, GuidedSetupSession::ACTIVATED])
                ->whereNull('activated_at')
                ->latest('id')
                ->first();

            if ($session === null) {
                return null;
            }

            $list = app(ActivationChecklist::class)->build($context->user, $session);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return ['view' => 'customer.ai-workspace._guided-setup', 'data' => ['guided' => [
            'url' => route('customer.guided-setup.show', ['session' => $session->uid], false),
            'done' => $list['prepared'],
            'missing' => $list['missing'],
            'toSwitchOn' => array_values(array_filter($list['approvals'], fn (array $a): bool => ! $a['done'])),
            'toReview' => $list['review'],
            'connections' => array_values(array_filter($list['connections'], fn (array $c): bool => in_array($c['status'], ['connected', 'not_connected'], true))),
        ]]];
    }
}
