<?php

namespace App\Library\Automation\Workflow\Executors;

use App\Enums\Automation\Workflow\WorkflowNodeType;
use App\Enums\Workspace\WorkspaceBusinessAccessScope;
use App\Library\Automation\Workflow\Contracts\NodeExecutionOutcome;
use App\Library\Automation\Workflow\Contracts\NodeExecutor;
use App\Library\Automation\Workflow\Runtime\ContactMergeFields;
use App\Library\Automation\Workflow\Runtime\StaffAlertDispatcher;
use App\Models\AutomationEnrollment;
use App\Models\AutomationWorkflowNode;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use App\Models\User;
use App\Notifications\WorkflowInternalNotification;
use App\Repositories\Contracts\WorkspaceMembershipBusinessRepository;
use App\Repositories\Contracts\WorkspaceMembershipRepository;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Automations V2 §10 — "Notify the team".
 *
 * WHO IS TOLD is the whole of this class, and it is answered against the
 * platform's existing authority model rather than a new one. There is no
 * "assignee" concept in this product and this slice does not invent one: the
 * recipients are the Business owner and the active Workspace members whose
 * business_access_scope actually covers this Business — the same predicate
 * BillingProfileManager and UsageWalletManager use to decide who may act on a
 * Business, minus their Admin-only restriction, because being told something is
 * not the same authority as changing it.
 *
 * Four exclusions fall out of that, and each is a way this could leak:
 *
 *   ANOTHER WORKSPACE'S MEMBERS  memberships are read for this Business's own
 *                                workspace only, so a member of a different
 *                                workspace is never even a candidate.
 *   INACTIVE MEMBERS             a deactivated membership is still a row; it is
 *                                filtered by is_active, not by its absence.
 *   MEMBERS WITHOUT ACCESS       scope `selected` means exactly the assigned
 *                                Businesses, checked against the real
 *                                workspace_membership_businesses rows.
 *   DUPLICATES                   the Business owner very often also holds a
 *                                membership, so recipients are keyed by user id
 *                                and each person is notified once.
 *
 * Side-effect class External: an interrupted notification step is failed and
 * never re-run, for the same reason a send is — the outcome is unknown, and a
 * duplicate is worse than a miss.
 */
class InternalNotificationNodeExecutor implements NodeExecutor
{
    public function __construct(
        private readonly WorkspaceMembershipRepository $memberships,
        private readonly WorkspaceMembershipBusinessRepository $membershipBusinesses,
        private readonly LocationAccessGuard $locations,
        private readonly StaffAlertDispatcher $staffAlerts,
    ) {
    }

    public function handles(): WorkflowNodeType
    {
        return WorkflowNodeType::InternalNotification;
    }

    public function execute(
        AutomationWorkflowNode $node,
        AutomationEnrollment $enrollment,
        Business $business,
        Contacts $contact,
    ): NodeExecutionOutcome {
        $config = is_array($node->config) ? $node->config : [];
        $message = is_string($config['message'] ?? null) ? trim((string) $config['message']) : '';

        if ($message === '') {
            return NodeExecutionOutcome::skipped('notification_config_invalid');
        }

        $template = $message;
        $message = ContactMergeFields::renderForEnrollment($message, $contact, $enrollment, $business);

        // Optional manual task ("call the lead"): a real, idempotent record staff can see and complete, created before the
        // notification so it exists even when nobody can be notified.
        $task = is_array($config['task'] ?? null) ? $config['task'] : null;
        if ($task !== null) {
            $title = ContactMergeFields::renderForEnrollment((string) ($task['title'] ?? $message), $contact, $enrollment, $business);
            $due = isset($task['due_in_hours']) ? \App\Library\Automation\Workflow\Runtime\BusinessSendWindow::forBusiness($business, true)->nextAllowed(\Illuminate\Support\Carbon::now()->addHours((int) $task['due_in_hours'])) : null;
            app(\App\Library\Tasks\ContactTaskManager::class)->createForStep(
                $business, $contact, (int) $enrollment->getKey(), (int) $node->getKey(), $title, $due,
                $enrollment->business_location_id === null ? null : (int) $enrollment->business_location_id,
            );
        }

        if (trim($message) === '') {
            return NodeExecutionOutcome::skipped('rendered_content_empty');
        }

        $recipients = $this->recipients($business, $enrollment->business_location_id === null ? null : (int) $enrollment->business_location_id);

        if ($recipients === []) {
            // Nobody can see this Business. Not a failure — there is simply no
            // one to tell, and ending a customer's journey over that would be
            // the wrong trade.
            return NodeExecutionOutcome::skipped('no_notification_recipients');
        }

        // Chosen staff and channels (in-app / email / SMS). A step saved without `staff_alert` — every existing
        // workflow — keeps the behaviour below exactly as it was.
        if (is_array($config['staff_alert'] ?? null)) {
            return $this->notifyChosenStaff($config['staff_alert'], $node, $enrollment, $business, $contact, $message, $recipients, $template);
        }

        $workflow = $enrollment->workflow;

        $notification = new WorkflowInternalNotification(
            businessName: (string) $business->name,
            workflowName: (string) ($workflow->name ?? 'Workflow'),
            contactReference: $this->maskedPhone($contact),
            message: $message,
            businessId: (int) $business->id,
            workflowId: (int) $enrollment->workflow_id,
        );

        try {
            Notification::send(array_values($recipients), $notification);
        } catch (Throwable $exception) {
            return NodeExecutionOutcome::failed('notification_exception: ' . class_basename($exception));
        }

        return NodeExecutionOutcome::succeeded(sprintf('Notified %d recipient(s)', count($recipients)));
    }

    /**
     * Deliver to the staff the workflow owner chose, per channel. A failed channel (say SMS, when the platform
     * number is unavailable) is recorded per recipient and never stops the other channels or the customer's journey.
     *
     * @param array<string, mixed> $staffAlert
     * @param array<int, User>     $eligible
     */
    private function notifyChosenStaff(array $staffAlert, AutomationWorkflowNode $node, AutomationEnrollment $enrollment, Business $business, Contacts $contact, string $message, array $eligible, string $template = ''): NodeExecutionOutcome
    {
        $selected = array_values(array_filter((array) ($staffAlert['recipients'] ?? []), 'is_int'));
        $channels = array_values(array_intersect(StaffAlertDispatcher::CHANNELS, (array) ($staffAlert['channels'] ?? [])));

        if ($selected === [] || $channels === []) {
            return NodeExecutionOutcome::skipped('notification_config_invalid');
        }

        try {
            $this->staffAlerts->deliver($node, $enrollment, $business, $contact, $message, $eligible, $selected, $channels, $template);
            $report = $this->staffAlerts->report($node, $enrollment, $selected, $channels);
        } catch (Throwable $exception) {
            return NodeExecutionOutcome::failed('notification_exception: ' . class_basename($exception));
        }

        // From the delivery ledger, so a retry reports the whole step (what was already sent plus what it just sent):
        //   nothing delivered  -> the step FAILS, with each channel's reason
        //   some delivered     -> succeeded, summarised as a partial delivery naming the failed channel(s); the journey continues
        //   everything         -> succeeded
        if ($report['sent'] === 0 && $report['failed'] === 0) {
            return NodeExecutionOutcome::skipped('no_notification_recipients');
        }

        return $report['sent'] === 0
            ? NodeExecutionOutcome::failed($report['summary'])
            : NodeExecutionOutcome::succeeded($report['summary']);
    }

    /**
     * The Business owner plus every active member who can see this Business,
     * each exactly once.
     *
     * LOCATION. For a journey pinned to a Location the notification names that
     * Location's contact and workflow, so a member is told only if the platform's
     * own Location ACL (LocationAccessGuard — never a second reach algorithm) lets
     * them into THAT Location. The owner always is. A journey with no pinned
     * Location keeps the Business-level audience.
     *
     * @return array<int, User> keyed by user id, which is what makes it a set
     */
    public function recipients(Business $business, ?int $locationId = null): array
    {
        $recipients = [];

        $owner = User::query()->find((int) $business->customer_id);

        if ($owner instanceof User) {
            $recipients[(int) $owner->id] = $owner;
        }

        $workspace = $business->workspace;

        if ($workspace === null) {
            return $recipients;
        }

        $location = $locationId === null
            ? null
            : BusinessLocation::query()->where('business_id', (int) $business->id)->find($locationId);

        foreach ($this->memberships->activeForWorkspace($workspace) as $membership) {
            // Defence in depth: activeForWorkspace() already filters is_active,
            // but this is the invariant the exclusion actually depends on, so it
            // is asserted where it matters rather than assumed of a helper.
            if (! $membership->is_active) {
                continue;
            }

            $covers = $membership->business_access_scope === WorkspaceBusinessAccessScope::All
                || $this->membershipBusinesses->isAssigned($membership, (int) $business->id);

            if (! $covers) {
                continue;
            }

            $userId = (int) $membership->user_id;

            if (isset($recipients[$userId])) {
                continue;
            }

            // Pinned Location: unproven or inaccessible means not told.
            if ($locationId !== null && ($location === null || ! $this->locations->userCanAccessLocation($userId, $location))) {
                continue;
            }

            $user = $membership->user;

            if ($user instanceof User) {
                $recipients[$userId] = $user;
            }
        }

        return $recipients;
    }

    private function maskedPhone(Contacts $contact): string
    {
        $digits = preg_replace('/\D/', '', (string) $contact->phone) ?? '';

        return strlen($digits) > 4 ? str_repeat('*', strlen($digits) - 4) . substr($digits, -4) : '****';
    }
}
