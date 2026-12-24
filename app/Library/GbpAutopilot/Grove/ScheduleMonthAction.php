<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientRefresher;
use App\Library\AgencySeo\Content\ContentCalendar;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantContext;
use App\Models\Business;

/** "Schedule posts for the next month." Fills the rolling 30-day calendar and queues the drafts for approval. */
final class ScheduleMonthAction extends PreparePostsAction
{
    protected const KEY = 'gbp_schedule_month';

    protected const TITLE = 'Schedule the next 30 days of Google posts';

    public function description(): string
    {
        return 'Fill the next 30 days of Google posts for one business or every eligible one, into the approval queue. args: client (business name; omit for all).';
    }

    public function rules(): array
    {
        return ['client' => ['nullable', 'string', 'max:120']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $manager = $this->manager($context);
        [$targets, $skipped] = $this->split($context, $manager, $args['client'] ?? null);

        return new ActionPreview(
            'Schedule the next 30 days of Google posts',
            [$this->line('Businesses', $this->names($targets)), $this->line('Skipped', $skipped === [] ? 'None' : implode('; ', array_slice($skipped, 0, 10)))],
            ['Plans posts at each business\'s posting frequency without repeating recent wording.', 'Every post waits for approval (or an existing Autopilot authorization); confirming this sends nothing to Google.'],
            [], null,
            ['targets' => array_map(fn (Business $b) => $b->uid, $targets)],
            'Schedule drafts',
        );
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $manager = $this->manager($context);
        $planned = $this->guard(function () use ($manager, $resolved): int {
            $seo = app(AgencySeoContext::class);
            $refresher = app(ClientRefresher::class);
            $n = 0;
            foreach ($this->scope->businesses($manager) as $business) {
                if (! in_array($business->uid, $resolved['targets'], true) || ($link = $seo->relationship((int) $manager->id, $business)) === null) {
                    continue;
                }
                $n += app(ContentCalendar::class)->prepare($manager, $business, (int) $link->id);
                $refresher->sync($link, $business, $refresher->drafts($link, $business));
            }

            return $n;
        });

        return new ActionOutcome($planned === 0 ? 'The next 30 days are already planned.' : $planned.' planned '.($planned === 1 ? 'draft is' : 'drafts are').' ready. Nothing has been sent to Google.',
            $this->approvalsUrl($manager, count($resolved['targets']) === 1 ? $resolved['targets'][0] : null), ['planned' => $planned]);
    }
}
