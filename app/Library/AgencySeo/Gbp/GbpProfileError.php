<?php

namespace App\Library\AgencySeo\Gbp;

/** A failure with a message safe to show; `permanent` means retrying the same request cannot help. */
final class GbpProfileError extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = false)
    {
        parent::__construct($message);
    }
}
