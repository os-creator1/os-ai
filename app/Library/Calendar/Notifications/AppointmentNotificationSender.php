<?php

namespace App\Library\Calendar\Notifications;

use App\Enums\Business\BusinessStatus;
use App\Enums\Calendar\AppointmentStatus;
use App\Library\Messaging\BusinessSmsSendingPath;
use App\Library\Messaging\DTO\LocationSendContext;
use App\Models\Appointment;
use App\Models\AppointmentNotification;
use App\Models\Business;
use App\Models\Campaigns;
use App\Models\Contacts;
use App\Library\Calendar\Zoom\ZoomLinkGate;
use App\Models\User;
use App\Notifications\Calendar\AppointmentCustomerNotification;
use App\Repositories\Contracts\CampaignRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Booking Notifications V1 — delivers ONE ledger row, at most once.
 *
 * AT-MOST-ONCE. The first thing deliver() does is flip the row pending -> sending
 * with a conditional UPDATE. Only the process that wins that update proceeds, so a
 * redelivered or retried job, a second worker and a re-run sweep all find the row
 * already claimed and do nothing. A crash after the claim leaves the row
 * `sending`: the outcome is unknown and it is never re-sent (the job runs once).
 *
 * EVERYTHING IS RE-CHECKED AT SEND TIME, never trusted from scheduling time:
 *   - the appointment must still be `scheduled`;
 *   - a reminder must still be bound to the appointment's CURRENT start;
 *   - a reminder whose appointment has begun is never sent;
 *   - for SMS: the Contact is still subscribed (an opt-out between booking and
 *     reminder stops the reminder), the booking-time transactional consent exists,
 *     and the canonical Location-aware sending path is ready.
 *
 * NEVER FAILS A BOOKING. This runs after the booking committed; every refusal is
 * a recorded `skipped` + reason code, every provider failure a recorded `failed`.
 */
class AppointmentNotificationSender
{
    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly BusinessSmsSendingPath $paths,
    ) {
    }

    public function deliver(int $notificationId): void
    {
        $now = Carbon::now('UTC');

        // Not yet due (an early or duplicated job): leave it pending for its time.
        $due = AppointmentNotification::query()->whereKey($notificationId)
            ->where('status', AppointmentNotification::STATUS_PENDING)
            ->where('scheduled_for', '<=', $now)
            ->exists();

        if (! $due) {
            return;
        }

        $claimed = AppointmentNotification::query()->whereKey($notificationId)
            ->where('status', AppointmentNotification::STATUS_PENDING)
            ->update(['status' => AppointmentNotification::STATUS_SENDING, 'attempted_at' => $now, 'updated_at' => $now]);

        if ($claimed !== 1) {
            return;
        }

        $row = AppointmentNotification::query()->find($notificationId);

        if ($row === null) {
            return;
        }

        try {
            [$status, $reason] = $this->attempt($row, $now);
        } catch (Throwable $exception) {
            // The outcome of a provider call that threw is unknown: a failure,
            // never a retry. Class name only: a transport message is not ours to log.
            Log::warning('Appointment notification failed.', [
                'appointment_notification_id' => $notificationId,
                'exception' => $exception::class,
            ]);
            [$status, $reason] = [AppointmentNotification::STATUS_FAILED, 'send_failed'];
        }

        $this->finish($row, $status, $reason);
    }

    /** Called by the job's failed() hook: a row still `sending` has an unknown outcome. */
    public function markFailed(int $notificationId, string $reason = 'outcome_unknown'): void
    {
        $this->finish(AppointmentNotification::query()->find($notificationId), AppointmentNotification::STATUS_FAILED, $reason);
    }

    /** @return array{0: string, 1: ?string} */
    private function attempt(AppointmentNotification $row, Carbon $now): array
    {
        $appointment = Appointment::query()->find($row->appointment_id);

        $isCancellation = $row->kind === AppointmentNotification::KIND_CANCELLATION;

        // A cancellation notice is the one message that is only ever sent for a cancelled appointment.
        if ($appointment === null || $appointment->status !== ($isCancellation ? AppointmentStatus::Cancelled : AppointmentStatus::Scheduled)) {
            return [AppointmentNotification::STATUS_CANCELLED, 'appointment_not_scheduled'];
        }

        $isReminder = $row->kind === AppointmentNotification::KIND_REMINDER;

        // A reschedule notice for a start the appointment has since left is obsolete: only the latest move is announced.
        if ($row->kind === AppointmentNotification::KIND_RESCHEDULED
            && ! $appointment->start_at->copy()->utc()->equalTo($row->appointment_start_at)) {
            return [AppointmentNotification::STATUS_CANCELLED, 'rescheduled'];
        }

        if ($isReminder) {
            // Bound to a start the appointment no longer has: obsolete, never sent.
            if (! $appointment->start_at->copy()->utc()->equalTo($row->appointment_start_at)) {
                return [AppointmentNotification::STATUS_CANCELLED, 'rescheduled'];
            }

            if ($appointment->start_at->lessThanOrEqualTo($now)) {
                return [AppointmentNotification::STATUS_SKIPPED, 'past_due'];
            }
        }

        $business = Business::query()->find($row->business_id);

        if ($business === null || $business->status !== BusinessStatus::Active) {
            return [AppointmentNotification::STATUS_SKIPPED, 'business_inactive'];
        }

        if ($isCancellation) {
            // Nothing to join any more: the details carry no Zoom link and no manage link.
            $details = AppointmentNotificationDetails::for($appointment, false, true);

            return $details === null
                ? [AppointmentNotification::STATUS_SKIPPED, 'details_unavailable']
                : $this->sendEmail($row, $details, false);
        }

        // Zoom: never send a confirmation or reminder that promises a video link which does not exist (yet).
        $zoomState = ZoomLinkGate::state($appointment);
        $zoomFallback = false;

        if ($zoomState === ZoomLinkGate::PENDING) {
            // The meeting is still being created (or moved). Put the row back; it is released the moment Zoom is ready.
            return [AppointmentNotification::STATUS_PENDING, 'zoom_pending'];
        }

        if ($zoomState === ZoomLinkGate::FAILED) {
            if ($isReminder || ! in_array($row->kind, [AppointmentNotification::KIND_CONFIRMATION, AppointmentNotification::KIND_RESCHEDULED], true) || ($row->kind === AppointmentNotification::KIND_CONFIRMATION && $row->occurrence_key !== 'confirmation')) {
                return [AppointmentNotification::STATUS_SKIPPED, 'zoom_unavailable'];
            }

            // Provisioning gave up: say plainly that the link will follow, never imply it is in this email.
            $zoomFallback = true;
        }

        $details = AppointmentNotificationDetails::for($appointment, $zoomFallback);

        if ($details === null) {
            return [AppointmentNotification::STATUS_SKIPPED, 'details_unavailable'];
        }

        if ($zoomFallback) {
            [$status] = $row->channel === AppointmentNotification::CHANNEL_EMAIL
                ? $this->sendEmail($row, $details, $isReminder)
                : $this->sendSms($row, $business, $details, $isReminder);

            return [$status, $status === AppointmentNotification::STATUS_SENT ? 'zoom_link_pending' : null];
        }

        return $row->channel === AppointmentNotification::CHANNEL_EMAIL
            ? $this->sendEmail($row, $details, $isReminder)
            : $this->sendSms($row, $business, $details, $isReminder);
    }

    /** @return array{0: string, 1: ?string} */
    private function sendEmail(AppointmentNotification $row, AppointmentNotificationDetails $details, bool $isReminder): array
    {
        $recipient = trim((string) $row->recipient_email);

        if ($recipient === '') {
            return [AppointmentNotification::STATUS_SKIPPED, 'no_email'];
        }

        if (\App\Library\PlatformOwner\ServiceSwitches::blocked((int) \App\Models\Business::query()->whereKey($row->business_id)->value('workspace_id'), \App\Library\PlatformOwner\ServiceSwitches::EMAIL)) {
            return [AppointmentNotification::STATUS_SKIPPED, 'email_switched_off'];
        }

        Notification::route('mail', $recipient)->notify(
            new AppointmentCustomerNotification($details, $isReminder, $this->customEmail($row, $details, $isReminder), $row->kind),
        );

        return [AppointmentNotification::STATUS_SENT, null];
    }

    /** @return array{0: string, 1: ?string} */
    private function sendSms(AppointmentNotification $row, Business $business, AppointmentNotificationDetails $details, bool $isReminder): array
    {
        if ($row->sms_consent_at === null) {
            return [AppointmentNotification::STATUS_SKIPPED, 'no_sms_consent'];
        }

        // Consent at the ACTION boundary: a Contact who opted out since booking is never texted.
        $contact = $row->contact_id === null ? null : Contacts::query()
            ->whereKey($row->contact_id)->where('business_id', $row->business_id)->first();

        if ($contact === null) {
            return [AppointmentNotification::STATUS_SKIPPED, 'contact_missing'];
        }

        if ($contact->status !== Contacts::STATUS_SUBSCRIBE) {
            return [AppointmentNotification::STATUS_SKIPPED, 'contact_unsubscribed'];
        }

        // The number the guest gave for THIS booking, never the live Contact phone.
        $phone = $this->paths->parsePhone((string) $row->recipient_phone);

        if ($phone === null) {
            return [AppointmentNotification::STATUS_SKIPPED, 'phone_invalid'];
        }

        $context = new LocationSendContext((int) $row->business_location_id, false);
        $path = $this->paths->resolveForLocation($business, $context);

        if (is_string($path)) {
            return [AppointmentNotification::STATUS_SKIPPED, $path];
        }

        $sendData = [
            'business_id' => (int) $business->id,
            'user_id' => (int) $business->customer_id,
            'message' => $this->smsText($row, $details, $isReminder),
            'sms_type' => 'plain',
            'originator' => 'sender_id',
            'sender_id' => $path['originator'],
            'location_send_context' => $context,
            // Deterministic: the managed dispatcher refuses a second send under it.
            'managed_operation_key' => 'calendar:appt:' . $row->appointment_id . ':sms:' . $row->occurrence_key,
        ];

        // A managed Business has no legacy gateway; only a BYO send carries one.
        if ($path['sending_server'] !== null) {
            $sendData['sending_server'] = $path['sending_server'];
        }

        $validation = $this->campaigns->checkQuickSendValidation($sendData)->getData();

        if (($validation->status ?? 'error') !== 'success') {
            return [AppointmentNotification::STATUS_SKIPPED, 'sender_rejected'];
        }

        $sendData['sender_id'] = $validation->sender_id;
        $sendData['sms_type'] = $validation->sms_type;
        $sendData['user'] = User::query()->find($validation->user_id);
        $sendData['country_code'] = $phone['country_code'];
        $sendData['recipient'] = $phone['recipient'];
        $sendData['region_code'] = $phone['region_code'];

        $campaign = new Campaigns();
        $campaign->business_id = (int) $business->id;

        $response = $this->campaigns->quickSend($campaign, $sendData)->getData();

        return in_array($response->status ?? 'error', ['success', 'info'], true)
            ? [AppointmentNotification::STATUS_SENT, null]
            : [AppointmentNotification::STATUS_FAILED, 'send_failed'];
    }

    /** The Booking Type's own text for this send, or null for the built-in wording. */
    private function customEmail(AppointmentNotification $row, AppointmentNotificationDetails $d, bool $isReminder): ?array
    {
        // Change notices use the built-in wording: the Booking Type's templates are for confirmations and reminders.
        if (in_array($row->kind, [AppointmentNotification::KIND_RESCHEDULED, AppointmentNotification::KIND_CANCELLATION], true)) {
            return null;
        }

        $kind = $isReminder ? 'reminder' : 'confirmation';
        $template = AppointmentNotificationContent::templateFor($this->typeOf($row), $kind, 'email', $row->offset_minutes);

        if ($template['subject'] === null && $template['body'] === null) {
            return null;
        }

        $defaults = AppointmentNotificationContent::defaults();
        $name = $this->customerName($row);

        return [
            'subject' => AppointmentNotificationContent::render($template['subject'] ?? $defaults[$kind . '_email_subject'], $d, $name),
            'body' => AppointmentNotificationContent::render($template['body'] ?? $defaults[$kind . '_email_body'], $d, $name),
        ];
    }

    private function smsText(AppointmentNotification $row, AppointmentNotificationDetails $d, bool $isReminder): string
    {
        $kind = $isReminder ? 'reminder' : 'confirmation';
        $template = AppointmentNotificationContent::templateFor($this->typeOf($row), $kind, 'sms', $row->offset_minutes);

        if ($template['body'] === null) {
            return self::smsBody($d, $isReminder);
        }

        return AppointmentNotificationContent::renderSms($template['body'], $d, $this->customerName($row));
    }

    private function typeOf(AppointmentNotification $row): ?\App\Models\BookingType
    {
        $typeId = Appointment::query()->whereKey($row->appointment_id)->value('booking_type_id');

        return $typeId === null ? null : \App\Models\BookingType::query()->find($typeId);
    }

    private function customerName(AppointmentNotification $row): string
    {
        if ($row->contact_id === null) {
            return '';
        }

        // A Contact's name lives in its identity fields (FIRST_NAME), not on the row.
        return trim((string) \Illuminate\Support\Facades\DB::table('contacts_custom_field as v')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->where('v.contact_id', $row->contact_id)
            ->where('f.tag', 'FIRST_NAME')
            ->orderBy('v.id')
            ->value('v.value'));
    }

    public static function smsBody(AppointmentNotificationDetails $d, bool $isReminder): string
    {
        $lead = $isReminder
            ? "{$d->businessName}: reminder, your {$d->bookingType} is on {$d->date} at {$d->startTime} {$d->zoneAbbr}."
            : "{$d->businessName}: your {$d->bookingType} is booked for {$d->date} at {$d->startTime} {$d->zoneAbbr}.";

        $parts = [$lead];

        if ($d->where !== null) {
            $parts[] = 'Where: ' . $d->where . '.';
        }

        if ($d->instructions !== null) {
            $parts[] = mb_strimwidth(preg_replace('/\s+/', ' ', $d->instructions) ?? '', 0, 140, '...');
        }

        if ($d->joinUrl !== null) {
            $parts[] = 'Join Zoom: ' . $d->joinUrl;
        } elseif ($d->zoomPending) {
            $parts[] = 'Your Zoom link will follow.';
        }

        $parts[] = 'Reply STOP to opt out.';

        return implode(' ', $parts);
    }

    private function finish(?AppointmentNotification $row, string $status, ?string $reason): void
    {
        if ($row === null) {
            return;
        }

        $now = Carbon::now('UTC');

        AppointmentNotification::query()->whereKey($row->id)
            ->where('status', AppointmentNotification::STATUS_SENDING)
            ->update([
                'status' => $status,
                'reason' => $reason,
                // A held row is re-queued by the sweep only after the normal delay; Zoom readiness releases it at once.
                'dispatched_at' => $status === AppointmentNotification::STATUS_PENDING ? $now : $row->dispatched_at,
                'sent_at' => $status === AppointmentNotification::STATUS_SENT ? $now : null,
                'updated_at' => $now,
            ]);
    }
}
