<?php

namespace App\Library\Demo\BrightFrame;

/**
 * Which BrightFrame tenant is being built, and how much of it.
 *
 *  - salesDemo(): the full staging sales demo (every module).
 *  - playReviewer(): the production account that Google Play / App Store reviewers sign in to in the mobile app.
 *    Only what the app shows (contacts and conversations), in its own Workspace, and with two-factor off,
 *    because a reviewer cannot receive the emailed code. Nothing public (no website), nothing scheduled.
 */
final class DemoProfile
{
    /** @param array<int, class-string<DemoStage>> $stages */
    private function __construct(
        public readonly string $workspaceName,
        public readonly string $planReason,
        public readonly array $stages,
        public readonly bool $twoFactorOff,
    ) {
    }

    public static function salesDemo(): self
    {
        return new self(
            BrightFrameData::WORKSPACE_NAME,
            'Sales demo account: complimentary Growth plan. Fictional data only; no billing.',
            [
                ServicesStage::class,
                ContactsStage::class,
                CrmStage::class,
                ConversationsStage::class,
                CalendarStage::class,
                FormsStage::class,
                AutomationsStage::class,
                WebsiteStage::class,
                GoogleAndAdsStage::class,
                SeoStage::class,
                PaymentsStage::class,
            ],
            false,
        );
    }

    public static function playReviewer(): self
    {
        return new self(
            BrightFrameData::REVIEWER_WORKSPACE_NAME,
            'App store reviewer account: complimentary Growth plan. Fictional data only; no billing, no sending.',
            [
                ContactsStage::class,
                ConversationsStage::class,
            ],
            true,
        );
    }
}
