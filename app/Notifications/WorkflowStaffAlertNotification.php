<?php

namespace App\Notifications;

use App\Library\Mail\SystemMailSender;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * Notify your team — the staff alert for ONE channel ('database' = in-app, or 'mail'), built by
 * StaffAlertDispatcher so each channel is delivered and recorded on its own.
 *
 * The lead's phone and email appear in the body only: never in the subject, the in-app title or any
 * other field. The email goes out through SystemMailSender, the same mailer, From name and From
 * address as account-verification email. Scalars only; sent synchronously (sendNow) so the delivery
 * record reflects the real outcome.
 */
class WorkflowStaffAlertNotification extends Notification
{
    public function __construct(
        public readonly string $channel,
        public readonly string $businessName,
        public readonly string $body,
        public readonly int $businessId,
        public readonly int $workflowId,
        public readonly ?int $locationId = null,
    ) {
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return [$this->channel];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = SystemMailSender::apply(new MailMessage())
            ->subject($this->businessName . ': new lead')
            ->greeting(__('locale.labels.hello') . ',');

        // One paragraph per block of the body (blocks are separated by a blank line), its lines kept as line breaks.
        foreach (preg_split('/\R\s*\R/', trim($this->body)) ?: [] as $block) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $block) ?: []), fn (string $l): bool => $l !== ''));

            if ($lines !== []) {
                // A plain string line is flattened to one line by the mailer; escaped HTML keeps the breaks.
                $message->line(new HtmlString(implode("<br>\n", array_map('e', $lines))));
            }
        }

        return $message->salutation(__('locale.labels.regards', ['appname' => config('app.name')]));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'automation_workflow_internal_notification',
            'business_id' => $this->businessId,
            'business_name' => $this->businessName,
            'workflow_id' => $this->workflowId,
            'business_location_id' => $this->locationId,
            'message' => $this->body,
        ];
    }
}
