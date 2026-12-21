<?php

namespace App\Library\Automation\Workflow\Runtime;

use App\Library\Messaging\ByoMessageDispatcher;
use App\Library\Messaging\E164Normalizer;
use App\Library\Messaging\Exceptions\ByoSenderNotReadyException;
use App\Library\Messaging\ManagedMessageDispatcher;
use App\Library\Messaging\PlatformStaffAlertSender;
use App\Library\SMSCounter;
use App\Models\AutomationEnrollment;
use App\Models\AutomationWorkflowNode;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\User;
use App\Notifications\WorkflowStaffAlertNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Notify your team — delivers one staff alert per selected staff member and channel, and records each outcome.
 *
 *   in_app  the database notification
 *   email   the system mailer (SystemMailSender: same sender as verification email), to the staff member's own address
 *   sms     the ONE platform alert number the Platform Owner selected (PlatformStaffAlertSender), to the staff member's
 *           own mobile. Never a business number: if the platform number is missing or unusable the SMS is recorded as
 *           failed and the other channels are unaffected.
 *
 * Every (run, step, staff, channel) has one automation_staff_alert_deliveries row, claimed before the send. A retry of
 * the step skips a channel already delivered and re-attempts only a failed one, so a failed SMS retry can never
 * duplicate a delivered email. A claim left in `sending` (outcome unknown) is never re-sent.
 */
class StaffAlertDispatcher
{
    public const CHANNELS = ['in_app', 'email', 'sms'];

    private const TABLE = 'automation_staff_alert_deliveries';

    public function __construct(private readonly PlatformStaffAlertSender $platformSender)
    {
    }

    /**
     * @param array<int, User> $recipients eligible staff keyed by user id (already proven to have access to the Business)
     * @param list<int>        $selected   the staff the workflow owner chose
     * @param list<string>     $channels
     *
     * @return array{sent: int, failed: int} counts per channel delivery
     */
    public function deliver(
        AutomationWorkflowNode $node,
        AutomationEnrollment $enrollment,
        Business $business,
        Contacts $contact,
        string $message,
        array $recipients,
        array $selected,
        array $channels,
        ?string $template = null,
    ): array {
        $facts = app(StaffAlertLeadFacts::class)->for($enrollment, $business, $contact, $template ?? $message, $message);
        $bodies = ['full' => $this->body($message, $business, $facts), 'sms' => $this->smsBody($message, $business, $facts)];
        $totals = ['sent' => 0, 'failed' => 0];

        foreach (array_values(array_unique(array_map('intval', $selected))) as $userId) {
            $user = $recipients[$userId] ?? null;

            // Only staff of THIS business: a selected id that is not eligible is never contacted.
            if (! $user instanceof User) {
                continue;
            }

            foreach (self::CHANNELS as $channel) {
                if (! in_array($channel, $channels, true)) {
                    continue;
                }

                $outcome = $this->deliverChannel($channel, $node, $enrollment, $business, $user, $channel === 'sms' ? $bodies['sms'] : $bodies['full']);

                if ($outcome !== null) {
                    $totals[$outcome]++;
                }
            }
        }

        return $totals;
    }

    private const LABELS = ['in_app' => 'In-app', 'email' => 'Email', 'sms' => 'SMS'];

    /**
     * What the delivery ledger says about this step run NOW (across the first attempt and any retries), for the selected
     * staff and channels: per channel, how many were delivered and how many failed and why.
     *
     * @param list<int>    $selected
     * @param list<string> $channels
     *
     * @return array{sent: int, failed: int, summary: string}
     */
    public function report(AutomationWorkflowNode $node, AutomationEnrollment $enrollment, array $selected, array $channels): array
    {
        $rows = DB::table(self::TABLE)
            ->where('enrollment_id', (int) $enrollment->getKey())
            ->where('node_id', (int) $node->getKey())
            ->whereIn('user_id', $selected)
            ->whereIn('channel', $channels)
            ->get(['channel', 'status', 'reason']);

        $sent = $failed = 0;
        $parts = [];

        foreach (self::CHANNELS as $channel) {
            $mine = $rows->where('channel', $channel);

            if ($mine->isEmpty()) {
                continue;
            }

            $ok = $mine->where('status', 'sent')->count();
            $bad = $mine->count() - $ok;
            $sent += $ok;
            $failed += $bad;

            if ($ok > 0) {
                $parts[] = self::LABELS[$channel] . ' ' . $ok . ' sent';
            }

            if ($bad > 0) {
                $reasons = $mine->where('status', '!=', 'sent')->pluck('reason')->map(fn ($r) => $r ?: 'unknown')->unique()->implode(', ');
                $parts[] = self::LABELS[$channel] . ' ' . $bad . ' failed (' . $reasons . ')';
            }
        }

        $lead = $failed === 0 ? 'Delivered' : ($sent === 0 ? 'Delivery failed' : 'Partial delivery');

        return ['sent' => $sent, 'failed' => $failed, 'summary' => $lead . ' — ' . implode('; ', $parts)];
    }

    /** @return 'sent'|'failed'|null null when this channel was already delivered (or is unknowable) and is left alone */
    private function deliverChannel(string $channel, AutomationWorkflowNode $node, AutomationEnrollment $enrollment, Business $business, User $user, string $body): ?string
    {
        $key = [
            'enrollment_id' => (int) $enrollment->getKey(),
            'node_id' => (int) $node->getKey(),
            'user_id' => (int) $user->id,
            'channel' => $channel,
        ];

        DB::table(self::TABLE)->insertOrIgnore($key + [
            'business_id' => (int) $business->id,
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The claim: only a pending or previously failed delivery may be attempted, and only one worker wins it.
        $claimed = DB::table(self::TABLE)->where($key)->whereIn('status', ['pending', 'failed'])->update([
            'status' => 'sending',
            'attempts' => DB::raw('attempts + 1'),
            'updated_at' => now(),
        ]);

        if ($claimed !== 1) {
            return null;
        }

        try {
            $reason = match ($channel) {
                'in_app' => $this->inApp($enrollment, $business, $user, $body),
                'email' => $this->email($enrollment, $business, $user, $body),
                default => $this->sms($node, $enrollment, $business, $user, $body, (int) DB::table(self::TABLE)->where($key)->value('attempts')),
            };
        } catch (Throwable $exception) {
            $reason = 'exception_' . class_basename($exception);
        }

        DB::table(self::TABLE)->where($key)->update([
            'status' => $reason === null ? 'sent' : 'failed',
            'reason' => $reason === null ? null : mb_substr($reason, 0, 64),
            'delivered_at' => $reason === null ? now() : null,
            'updated_at' => now(),
        ]);

        return $reason === null ? 'sent' : 'failed';
    }

    private function inApp(AutomationEnrollment $enrollment, Business $business, User $user, string $body): ?string
    {
        Notification::sendNow($user, $this->notification('database', $enrollment, $business, $body));

        return null;
    }

    private function email(AutomationEnrollment $enrollment, Business $business, User $user, string $body): ?string
    {
        if (trim((string) $user->email) === '') {
            return 'missing_email';
        }

        Notification::sendNow($user, $this->notification('mail', $enrollment, $business, $body));

        return null;
    }

    private function sms(AutomationWorkflowNode $node, AutomationEnrollment $enrollment, Business $business, User $user, string $body, int $attempt): ?string
    {
        $mobile = trim((string) ($user->customer?->phone ?? ''));

        if ($mobile === '') {
            return 'missing_mobile';
        }

        $to = E164Normalizer::normalize($mobile);

        if ($to === null) {
            return 'invalid_mobile';
        }

        $sender = $this->platformSender->resolve();

        if ($sender === null) {
            // Never a substitute: not this business's number, not another.
            return 'platform_sms_unavailable';
        }

        // One operation key per ATTEMPT: the dispatchers replay a recorded (even rejected) result for a reused key, so a
        // retry of a failed text needs a new key; the delivery claim guarantees one attempt per number.
        $key = sprintf('staffalert:%d:%d:%d:a%d', (int) $enrollment->getKey(), (int) $node->getKey(), (int) $user->id, $attempt);

        // Segments of the FINAL rendered SMS body (lead details and note included), counted the way campaign sends are.
        $segments = (string) max(1, (int) (new SMSCounter())->count($body)->messages);

        try {
            // Both transports are the existing ones: the managed dispatcher for a managed number, the BYO dispatcher
            // (agency Telnyx channel) for an owner-configured BYO sender.
            $result = $sender['kind'] === 'byo'
                ? app(ByoMessageDispatcher::class)->dispatch($sender['business'], $sender['channel'], $to, $body, $key, [], $segments)
                : app(ManagedMessageDispatcher::class)->dispatch($sender['business'], $to, $body, $key, [], $segments, null, $sender['number']);
        } catch (ByoSenderNotReadyException) {
            // The owner's BYO sender is chosen but not usable: failed and recorded, never swapped for another sender.
            return 'platform_sms_unavailable';
        }

        return $result->accepted ? null : 'sms_rejected';
    }

    private function notification(string $channel, AutomationEnrollment $enrollment, Business $business, string $body): WorkflowStaffAlertNotification
    {
        return new WorkflowStaffAlertNotification($channel, (string) $business->name, $body, (int) $business->id, (int) $enrollment->workflow_id, $enrollment->business_location_id === null ? null : (int) $enrollment->business_location_id);
    }

    /** SMS lines stay short: the note and each detail on one line, the customer's message cut to this length. */
    private const SMS_MESSAGE_MAX = 120;

    /**
     * The in-app and email alert: the owner's note, the business, then the lead's details that have a value and the
     * note does not already show, in readable groups:
     *
     *   <note>
     *
     *   Business: Acme Events
     *
     *   Name: ... / Phone: ... / Email: ...
     *
     *   Event details
     *   Event type: ... / Event date: ... / Guest count: ... / Venue: ... / City: ... / Service: ... / Start time: ...
     *
     *   Additional message:
     *   ...
     *
     * @param array{identity: list<array{0: string, 1: string}>, event: list<array{0: string, 1: string}>, message: ?string, other: ?string} $facts
     */
    private function body(string $message, Business $business, array $facts): string
    {
        $line = fn (array $fact): string => $fact[0] . ': ' . $fact[1];

        $blocks = [
            trim($message),
            'Business: ' . $business->name,
            implode("\n", array_map($line, $facts['identity'])),
            $facts['event'] === [] ? '' : "Event details\n" . implode("\n", array_map($line, $facts['event'])),
            $facts['message'] === null ? '' : "Additional message:\n" . $facts['message'],
            $facts['other'] === null ? '' : "Other answers:\n" . $facts['other'],
        ];

        return implode("\n\n", array_filter($blocks, fn (string $block): bool => trim($block) !== ''));
    }

    /** The SMS: the same details, one per line, no headings; the customer's message shortened; other answers left to the email. */
    private function smsBody(string $message, Business $business, array $facts): string
    {
        $lines = [trim($message), 'Business: ' . $business->name];

        foreach (array_merge($facts['identity'], $facts['event']) as [$label, $value]) {
            $lines[] = $label . ': ' . $value;
        }

        if ($facts['message'] !== null) {
            $text = preg_replace('/\s+/', ' ', $facts['message']) ?? '';
            $lines[] = 'Message: ' . (mb_strlen($text) > self::SMS_MESSAGE_MAX ? rtrim(mb_substr($text, 0, self::SMS_MESSAGE_MAX - 1)) . '…' : $text);
        }

        return implode("\n", array_filter($lines, fn (string $line): bool => trim($line) !== ''));
    }
}
