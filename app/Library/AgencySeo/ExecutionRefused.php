<?php

namespace App\Library\AgencySeo;

/** This approved action must not run (changed, no longer permitted, not possible). The message is shown to the agency. */
final class ExecutionRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly TaskStatus $status = TaskStatus::Failed)
    {
        parent::__construct($message);
    }
}
