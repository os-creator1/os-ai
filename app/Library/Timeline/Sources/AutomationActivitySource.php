<?php

namespace App\Library\Timeline\Sources;

use App\Enums\Automation\AutomationExecutionStatus;
use App\Enums\Automation\Workflow\EnrollmentStatus;
use App\Enums\Automation\Workflow\StepRunStatus;
use App\Enums\Automation\Workflow\WorkflowNodeType;
use App\Enums\Timeline\TimelineItemKind;
use App\Enums\Timeline\TimelineTone;
use App\Library\Timeline\Contracts\TimelineSource;
use App\Library\Timeline\TimelineItem;
use App\Library\Timeline\TimelineSubject;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What automations did with this person that a person would want to know —
 * never the machinery.
 *
 * Automations V2 (`automation_enrollments`, `automation_step_runs`):
 *   - joining an automation, and how the journey ended;
 *   - the outcome of a step that acts on the person or the team: sending a
 *     text, updating contact details, notifying the team.
 * Wait, If/Else, End and the trigger itself are internal and never appear.
 *
 * B4 Business Automations (`automation_executions`): the outcome of each run.
 *
 * CONTACT-KEYED. Every one of these rows names a contact, so nothing is shown
 * unless the conversation resolves to exactly one Contact of this Business.
 *
 * NEVER TWICE. A V2 text that was stamped on its `reports` row shows as that
 * message (AttributedOutboundMessagesSource represents the step), so its card
 * is dropped. A failed or skipped step always ends the journey, and its card
 * already says why, so it represents that journey's ending too.
 *
 * Stored reason codes are translated into plain words when they are known and
 * left out when they are not: a raw code is never shown.
 */
final class AutomationActivitySource implements TimelineSource
{
    private const OUTCOME_STEP_TYPES = [
        WorkflowNodeType::SendSms->value,
        WorkflowNodeType::UpdateContactField->value,
        WorkflowNodeType::InternalNotification->value,
        WorkflowNodeType::CallMeThenCallLead->value,
        WorkflowNodeType::MoveOpportunity->value,
        WorkflowNodeType::SendBookingLink->value,
        WorkflowNodeType::SendForm->value,
        WorkflowNodeType::SendQuestionnaire->value,
        WorkflowNodeType::CreateSendProposal->value,
        WorkflowNodeType::RequestPayment->value,
    ];

    /** Known reason codes → what a person reads. Prefix matched: some codes carry a suffix. */
    private const REASONS = [
        'contact_unsubscribed' => 'This person is unsubscribed',
        'contact_phone_invalid' => 'The phone number is not valid',
        'no_business_sending_path' => 'No sending number is set up',
        'channel_unavailable' => 'No sending number is set up',
        'sender_rejected' => 'The sender was not accepted',
        'country_not_covered' => 'This country is not covered by the plan',
        'no_active_subscription' => 'There is no active plan',
        'plan_inactive' => 'There is no active plan',
        'send_config_invalid' => 'The automation message is not set up',
        'mms_media_missing' => 'The automation message is not set up',
        'send_failed' => 'The message could not be sent',
        'send_exception' => 'The message could not be sent',
        // Location run-scope.
        'location_sender_unavailable' => 'No text-message number is set up for this location',
        'contact_outside_workflow_location' => 'The contact is no longer at this automation\'s location',
        'run_location_mismatch' => 'This automation does not cover that location',
        'resource_outside_workflow_location' => 'That belongs to a different location',
        // Call me, then call the lead.
        'call_not_started_no_mobile_device' => 'The staff member has no signed-in phone to ring',
        'call_not_started_staff_no_access' => 'The staff member no longer has access',
        'call_not_started_calling_not_permitted' => 'The staff member is not permitted to place calls',
        'call_not_started_lead_phone_invalid' => 'The lead has no valid phone number',
        'call_not_started_lead_do_not_call' => 'The lead is on the do-not-contact list',
        'call_not_started_outside_calling_hours' => 'It is outside calling hours',
        'call_not_started_sender_unavailable' => 'The chosen calling number is no longer available',
        'call_config_invalid' => 'The call step is not set up correctly',
        // Cross-domain actions.
        'opportunity_not_found' => 'There is no open opportunity to move',
        'opportunity_ambiguous' => 'There is more than one open opportunity, so none was moved',
        'stage_unavailable' => 'The stage is no longer available',
        'move_refused' => 'The opportunity could not be moved',
        'booking_type_unavailable' => 'The booking type is no longer available',
        'form_deployment_unavailable' => 'The form has no public link at this location',
        'form_unavailable' => 'The form is no longer available',
        'questionnaire_unavailable' => 'The questionnaire is no longer available',
        'contact_email_unavailable' => 'The contact has no single valid email address',
        'catalog_item_unavailable' => 'The product or package is no longer available',
        'document_location_unresolved' => 'No single location could be chosen for the document',
        'document_unavailable' => 'Proposals are not available on this plan',
        'document_refused' => 'The proposal could not be created',
        'document_not_found' => 'There is no document to request payment for',
        'document_not_payable' => 'The document is not waiting for payment',
        'nothing_to_pay' => 'Nothing is left to pay',
        'payment_request_unavailable' => 'Payments are not set up',
        'payment_request_refused' => 'The payment request could not be sent',
        'email_refused' => 'The email could not be sent',
        'email_failed' => 'The email could not be sent',
    ];

    public static function stepKey(int $stepRunId): string
    {
        return 'automation_step:' . $stepRunId;
    }

    public static function enrollmentEndKey(int $enrollmentId): string
    {
        return 'automation_enrollment_end:' . $enrollmentId;
    }

    public function recent(TimelineSubject $subject, int $limit): array
    {
        if ($subject->contact === null || (int) $subject->contact->business_id !== (int) $subject->business->id) {
            return [];
        }

        $businessId = (int) $subject->business->id;
        $contactId = (int) $subject->contact->id;

        // Three ledgers, one bound: each read takes its newest $limit rows, so
        // the newest $limit items across all three are always among them.
        $items = array_merge(
            $this->enrollments($businessId, $contactId, $limit),
            $this->steps($businessId, $contactId, $limit),
            $this->executions($businessId, $contactId, $limit),
        );

        usort($items, static fn (TimelineItem $a, TimelineItem $b): int => [$b->at->getTimestamp(), $b->sequence] <=> [$a->at->getTimestamp(), $a->sequence]);

        return array_slice($items, 0, $limit);
    }

    /** @return list<TimelineItem> */
    private function enrollments(int $businessId, int $contactId, int $limit): array
    {
        $items = [];

        $rows = DB::table('automation_enrollments as e')
            ->join('automation_workflows as w', function (JoinClause $join) use ($businessId): void {
                $join->on('w.id', '=', 'e.workflow_id')->where('w.business_id', $businessId);
            })
            ->where('e.business_id', $businessId)
            ->where('e.contact_id', $contactId)
            // By the journey's latest event, so a long journey that only just
            // ended is not pushed out by newer enrollments that have not.
            ->orderByRaw('COALESCE(e.completed_at, e.enrolled_at) DESC')
            ->orderByDesc('e.id')
            ->limit($limit)
            ->get(['e.id', 'e.status', 'e.enrolled_at', 'e.completed_at', 'w.name']);

        foreach ($rows as $row) {
            $name = self::name($row->name);

            $items[] = new TimelineItem(
                key: 'automation_enrollment:' . $row->id,
                kind: TimelineItemKind::Activity,
                at: self::time($row->enrolled_at),
                title: 'Added to automation ' . $name,
                icon: 'zap',
                sequence: (int) $row->id,
            );

            if ($row->completed_at === null) {
                continue;
            }

            $ended = match ($row->status) {
                EnrollmentStatus::Completed->value => ['Finished automation ' . $name, TimelineTone::Neutral],
                EnrollmentStatus::Exited->value => ['Left automation ' . $name, TimelineTone::Neutral],
                EnrollmentStatus::Cancelled->value => ['Removed from automation ' . $name, TimelineTone::Neutral],
                EnrollmentStatus::Failed->value => ['Automation ' . $name . ' stopped', TimelineTone::Warning],
                default => null,
            };

            if ($ended !== null) {
                $items[] = new TimelineItem(
                    key: self::enrollmentEndKey((int) $row->id),
                    kind: TimelineItemKind::Activity,
                    at: self::time($row->completed_at),
                    title: $ended[0],
                    tone: $ended[1],
                    icon: 'zap',
                    sequence: (int) $row->id,
                );
            }
        }

        return $items;
    }

    /** @return list<TimelineItem> */
    private function steps(int $businessId, int $contactId, int $limit): array
    {
        return DB::table('automation_step_runs as s')
            ->join('automation_enrollments as e', function (JoinClause $join) use ($businessId): void {
                $join->on('e.id', '=', 's.enrollment_id')->where('e.business_id', $businessId);
            })
            ->join('automation_workflows as w', function (JoinClause $join) use ($businessId): void {
                $join->on('w.id', '=', 'e.workflow_id')->where('w.business_id', $businessId);
            })
            ->where('s.business_id', $businessId)
            ->where('e.contact_id', $contactId)
            ->whereIn('s.node_type', self::OUTCOME_STEP_TYPES)
            ->whereIn('s.status', [StepRunStatus::Succeeded->value, StepRunStatus::Failed->value, StepRunStatus::Skipped->value])
            ->orderByDesc('s.id')
            ->limit($limit)
            ->get(['s.id', 's.enrollment_id', 's.node_type', 's.status', 's.completed_at', 's.updated_at', 's.safe_error_summary', 'w.name'])
            ->map(function (object $row): TimelineItem {
                $succeeded = $row->status === StepRunStatus::Succeeded->value;

                return new TimelineItem(
                    key: self::stepKey((int) $row->id),
                    kind: TimelineItemKind::Activity,
                    at: self::time($row->completed_at ?? $row->updated_at),
                    title: self::outcomeSentence(self::name($row->name), self::stepAction($row->node_type), $succeeded),
                    detail: $succeeded ? null : self::reason($row->safe_error_summary),
                    tone: $succeeded ? TimelineTone::Neutral : TimelineTone::Warning,
                    icon: 'zap',
                    // A failed or skipped step always ends the journey; its card is the ending.
                    represents: $succeeded ? [] : [self::enrollmentEndKey((int) $row->enrollment_id)],
                    sequence: (int) $row->id,
                );
            })
            ->all();
    }

    /** @return list<TimelineItem> */
    private function executions(int $businessId, int $contactId, int $limit): array
    {
        return DB::table('automation_executions as x')
            ->join('automations as a', function (JoinClause $join) use ($businessId): void {
                $join->on('a.id', '=', 'x.automation_id')->where('a.business_id', $businessId);
            })
            ->where('x.business_id', $businessId)
            ->where('x.contact_id', $contactId)
            ->whereIn('x.status', [AutomationExecutionStatus::Succeeded->value, AutomationExecutionStatus::Failed->value, AutomationExecutionStatus::Skipped->value])
            ->orderByDesc('x.id')
            ->limit($limit)
            ->get(['x.id', 'x.status', 'x.completed_at', 'x.updated_at', 'x.safe_error_summary', 'a.name', 'a.action_type'])
            ->map(function (object $row): TimelineItem {
                $succeeded = $row->status === AutomationExecutionStatus::Succeeded->value;

                return new TimelineItem(
                    key: 'automation_execution:' . $row->id,
                    kind: TimelineItemKind::Activity,
                    at: self::time($row->completed_at ?? $row->updated_at),
                    title: self::outcomeSentence(self::name($row->name), $row->action_type === 'update_contact_field' ? 'update' : 'text', $succeeded),
                    detail: $succeeded ? null : self::reason($row->safe_error_summary),
                    tone: $succeeded ? TimelineTone::Neutral : TimelineTone::Warning,
                    icon: 'zap',
                    sequence: (int) $row->id,
                );
            })
            ->all();
    }

    private static function stepAction(string $nodeType): string
    {
        return match ($nodeType) {
            WorkflowNodeType::UpdateContactField->value => 'update',
            WorkflowNodeType::InternalNotification->value => 'notify',
            WorkflowNodeType::CallMeThenCallLead->value => 'call',
            WorkflowNodeType::MoveOpportunity->value => 'move',
            WorkflowNodeType::SendBookingLink->value => 'booking',
            WorkflowNodeType::SendForm->value, WorkflowNodeType::SendQuestionnaire->value => 'form',
            WorkflowNodeType::CreateSendProposal->value => 'proposal',
            WorkflowNodeType::RequestPayment->value => 'payment',
            default => 'text',
        };
    }

    private static function outcomeSentence(string $name, string $action, bool $succeeded): string
    {
        return match ([$action, $succeeded]) {
            ['text', true] => "Automation {$name} sent a text",
            ['text', false] => "Automation {$name} did not send a text",
            ['update', true] => "Automation {$name} updated contact details",
            ['update', false] => "Automation {$name} did not update contact details",
            ['notify', true] => "Automation {$name} notified your team",
            ['call', true] => "Automation {$name} asked a team member to call this lead",
            ['call', false] => "Automation {$name} did not start a call to this lead",
            ['move', true] => "Automation {$name} moved an opportunity",
            ['move', false] => "Automation {$name} did not move an opportunity",
            ['booking', true] => "Automation {$name} sent a booking link",
            ['booking', false] => "Automation {$name} did not send a booking link",
            ['form', true] => "Automation {$name} sent a form",
            ['form', false] => "Automation {$name} did not send a form",
            ['proposal', true] => "Automation {$name} sent a proposal",
            ['proposal', false] => "Automation {$name} did not send a proposal",
            ['payment', true] => "Automation {$name} requested a payment",
            ['payment', false] => "Automation {$name} did not request a payment",
            default => "Automation {$name} did not notify your team",
        };
    }

    /** What a person reads for a known reason code (the history and log panels reuse it). */
    public static function reason(?string $code): ?string
    {
        $code = trim((string) $code);

        foreach (self::REASONS as $prefix => $words) {
            if ($code !== '' && str_starts_with($code, $prefix)) {
                return $words;
            }
        }

        return null;
    }

    private static function name(?string $name): string
    {
        $name = trim((string) $name);

        return $name === '' ? '(unnamed)' : '“' . $name . '”';
    }

    private static function time(mixed $value): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $value, config('app.timezone'));
    }
}
