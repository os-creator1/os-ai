<?php

namespace App\Library\GbpPublishing;

use RuntimeException;

/** A queue item that cannot be sent for a local reason (its photo is gone, its text is invalid); never retried. */
final class GbpItemNotSendable extends RuntimeException
{
}
