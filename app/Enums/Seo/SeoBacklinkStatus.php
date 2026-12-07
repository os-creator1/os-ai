<?php

namespace App\Enums\Seo;

enum SeoBacklinkStatus: string
{
    case Open = 'open';
    case Sending = 'sending';
    case Sent = 'sent';
    case SendFailed = 'send_failed';
    case Verified = 'verified';
    case Dismissed = 'dismissed';
    case Blocked = 'blocked';

    /** The owner can still act on it (approve, edit, add a contact, dismiss). */
    public function isActionable(): bool
    {
        return $this === self::Open || $this === self::SendFailed;
    }

    /** @return list<string> */
    public static function actionableValues(): array
    {
        return [self::Open->value, self::SendFailed->value];
    }
}
