<?php

namespace App\Library\AgencySeo;

/** A provider request failed. $chargedMicros is what it reported charging, or null when that is unknown. */
final class ProviderCallFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $chargedMicros = null)
    {
        parent::__construct($message);
    }
}
