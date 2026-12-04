<?php

namespace App\Notifications;

use App\Models\FreeToolRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the internal MotionGrove account owner that someone asked for a free review on the Free Tools pages, with what they
 * asked for and where it came from. It is an internal heads-up: the request itself is already saved (FreeToolRequest and the
 * Contact), so a failed email never loses it.
 */
class FreeToolReviewRequested extends Notification
{
    use Queueable;

    public function __construct(private readonly FreeToolRequest $request, private readonly string $label, private readonly ?string $subject = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject($this->subject ?? 'New free review request: '.$this->label)
            ->line($this->label.' requested by '.$this->request->name.' <'.$this->request->email.'>.');

        if ($this->request->email_requested_at) {
            $message->line('They asked for the finished preview by email: please follow up with them.');
        } elseif ($this->request->calendar_opened_at) {
            $message->line('They opened the booking calendar. That is not a booking: it exists only when an appointment appears.');
        }
        foreach ((array) $this->request->details as $key => $value) {
            $message->line(ucfirst((string) $key).': '.$value);
        }
        foreach ((array) $this->request->source as $key => $value) {
            $message->line('Source '.$key.': '.(is_bool($value) ? ($value ? 'yes' : 'no') : $value));
        }

        return $message->line('This is a request for a review prepared by a person. It is also saved as a Contact in the internal account.');
    }
}
