<?php

namespace App\Library\AgencySeo\Google;

/** A Google failure with a message that is safe to show. No token or response body is carried. */
final class GoogleSeoError extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $revoked = false)
    {
        parent::__construct($message);
    }
}
