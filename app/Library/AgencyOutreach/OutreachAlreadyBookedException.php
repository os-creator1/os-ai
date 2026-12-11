<?php

namespace App\Library\AgencyOutreach;

/** Thrown inside the booking transaction when a concurrent run already booked this prospect: rolls the second appointment back. */
final class OutreachAlreadyBookedException extends \RuntimeException
{
}
