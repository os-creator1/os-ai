<?php

namespace App\Library\Automation\Calling;

use RuntimeException;

/** A refusal the mobile API reports as {error:{code,message}} with this HTTP status. */
final class AutomationCallRefusedException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
