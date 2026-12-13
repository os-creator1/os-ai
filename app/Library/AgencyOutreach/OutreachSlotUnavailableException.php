<?php

namespace App\Library\AgencyOutreach;

/** The booking engine refused the slot (someone took it, hours changed, the type was deactivated ...). */
final class OutreachSlotUnavailableException extends \RuntimeException
{
}
