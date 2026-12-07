<?php

namespace App\Exceptions\Seo;

use RuntimeException;

/** A refused Backlinks action. ACCESS_DENIED is rendered as 404 by the controller; every other reason has an owner-facing sentence. */
final class SeoBacklinkException extends RuntimeException
{
    public const ACCESS_DENIED = 'access_denied';
    public const NOT_ACTIONABLE = 'not_actionable';
    public const NO_RECIPIENT = 'no_recipient';
    public const SUPPRESSED = 'suppressed';
    public const VENUE_BLOCKED = 'venue_blocked';
    public const NO_SENDER = 'no_sender';
    public const INVALID_INPUT = 'invalid_input';
    public const UNCONFIRMED = 'unconfirmed';
    public const SEND_REFUSED = 'send_refused';

    public function __construct(public readonly string $reason, private readonly string $customerText)
    {
        parent::__construct($reason);
    }

    public static function accessDenied(): self
    {
        return new self(self::ACCESS_DENIED, 'Not found.');
    }

    public static function because(string $reason, string $text): self
    {
        return new self($reason, $text);
    }

    public function customerMessage(): string
    {
        return $this->customerText;
    }
}
