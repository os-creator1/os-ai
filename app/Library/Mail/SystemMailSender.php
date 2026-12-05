<?php

namespace App\Library\Mail;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * THE one answer to "who does MotionGrove's own system mail come from?".
 *
 * Account-verification email (BrandedVerifyEmail, the live path behind User::sendEmailVerificationNotification) and the Notify-your-team staff
 * alerts both take their mailer, From address and From name from here, so a change to the
 * system mailer settings (Platform Owner -> System email, which writes `mail.default` and
 * `mail.from.*`) applies to both and the two can never drift apart.
 */
final class SystemMailSender
{
    public static function mailer(): ?string
    {
        $mailer = config('mail.default');

        return is_string($mailer) && $mailer !== '' ? $mailer : null;
    }

    public static function address(): string
    {
        return (string) config('mail.from.address');
    }

    public static function name(): ?string
    {
        $name = config('mail.from.name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public static function apply(MailMessage $message): MailMessage
    {
        $message->from(self::address(), self::name());

        if (self::mailer() !== null) {
            $message->mailer(self::mailer());
        }

        return $message;
    }
}
