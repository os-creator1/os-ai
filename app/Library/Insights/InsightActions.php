<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Conversations\BusinessConversationReadModel;
use App\Models\Business;
use Carbon\CarbonImmutable;

/**
 * For a recommendation the AI engine can actually help with: the registered
 * capability to PREPARE and its arguments. This only describes a proposal. The
 * engine builds the preview, checks permission and waits for confirmation;
 * nothing here executes or sends. Text is fixed wording the person can edit
 * before anything leaves the Business.
 */
class InsightActions
{
    public const FOLLOW_UP_TEXT = 'Hi, thanks for getting in touch, and sorry for the wait. Are you still looking for help? Happy to answer any questions.';

    private const REPLY_TYPES = ['conversations.inbound_awaiting_reply:v1', 'responses.slow_first_response:v1', 'crm.unanswered_new_leads:v1'];

    // Only findings that mean something is already overdue: the reminder capability lists nothing else.
    private const REMINDER_TYPES = ['payments.overdue_balance:v1'];

    private const PROMOTION_TYPES = ['schedule.availability_gaps:v1', 'schedule.open_high_demand_dates:v1'];

    public function __construct(private readonly BusinessConversationReadModel $conversations)
    {
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array{tool: string, args: array<string, mixed>, label: string}|null
     */
    public function for(Business $business, int $userId, string $type, array $evidence): ?array
    {
        if (in_array($type, self::REPLY_TYPES, true)) {
            $waiting = $this->conversations->awaitingReplyConversations($business, $userId, 1);

            return $waiting === [] ? null : ['tool' => 'draft_reply', 'label' => 'Prepare a follow-up',
                'args' => ['conversation_ref' => $waiting[0]['uid'], 'message' => self::FOLLOW_UP_TEXT]];
        }

        if (in_array($type, self::REMINDER_TYPES, true)) {
            return ['tool' => 'prepare_payment_reminders', 'args' => [], 'label' => 'Prepare reminders'];
        }

        if (in_array($type, self::PROMOTION_TYPES, true)) {
            return $this->promotion($business, (array) ($evidence['dates'] ?? []));
        }

        if ($type === 'automations.missing_followup:v1') {
            return ['tool' => 'prepare_automation', 'args' => ['name' => 'New lead follow-up', 'trigger' => 'opportunity_created'], 'label' => 'Prepare automation'];
        }

        return null;
    }

    private function promotion(Business $business, array $dates): ?array
    {
        $dates = array_slice(array_values(array_filter($dates, 'is_string')), 0, 4);

        if ($dates === []) {
            return null;
        }

        $list = implode(', ', array_map(fn (string $d): string => CarbonImmutable::parse($d)->format('l, F j'), $dates));
        $name = trim((string) $business->name);

        return ['tool' => 'draft_newsletter', 'label' => 'Prepare a promotion', 'args' => [
            'name' => 'Open dates ' . CarbonImmutable::parse($dates[0])->format('M j'),
            'subject' => mb_substr($name . ' has open dates', 0, 180),
            'body' => "Hello,\n\nWe still have availability on: {$list}.\n\nIf one of these dates works for you, reply to this email and we will hold it while we talk through the details.\n\n{$name}",
        ]];
    }
}
