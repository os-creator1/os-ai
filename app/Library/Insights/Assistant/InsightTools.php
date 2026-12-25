<?php

declare(strict_types=1);

namespace App\Library\Insights\Assistant;

use App\Library\Assistant\Modules\AssistantToolProvider;

/** Business Intelligence's own capabilities, registered through the engine's module tag (contract §3). */
final class InsightTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'business';
    }

    public function reads(): array
    {
        return [BusinessBriefingTool::class];
    }

    public function actions(): array
    {
        return [PreparePaymentRemindersTool::class, PrepareReviewRepliesTool::class];
    }

    public function keywords(): array
    {
        return ['briefing', 'brief', 'today', 'reminder', 'reminders', 'overdue', 'insight', 'insights', 'review', 'reviews'];
    }
}
