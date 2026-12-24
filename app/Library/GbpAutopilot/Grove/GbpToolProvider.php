<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\Assistant\Modules\AssistantToolProvider;

/** The Google Business Profile adapters for the shared assistant (docs/seo/GBP-AUTOPILOT.md). */
final class GbpToolProvider implements AssistantToolProvider
{
    public function module(): string
    {
        return 'gbp';
    }

    public function reads(): array
    {
        return [UnansweredReviewsRead::class, CompetitorGapsRead::class, AttentionRead::class];
    }

    public function actions(): array
    {
        return [PreparePostsAction::class, ScheduleMonthAction::class, ChangeHoursAction::class, HolidayHoursAction::class,
            ImproveDescriptionAction::class, ServiceDescriptionsAction::class];
    }

    public function keywords(): array
    {
        return ['google', 'review', 'reviews', 'post', 'posts', 'hours', 'holiday', 'profile', 'description', 'seo', 'client', 'clients', 'competitor', 'competitors'];
    }
}
