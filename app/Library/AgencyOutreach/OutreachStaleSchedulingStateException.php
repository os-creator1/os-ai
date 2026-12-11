<?php

namespace App\Library\AgencyOutreach;

/** Thrown inside the booking transaction when the confirmed offer is no longer the stored one: rolls the appointment back. */
final class OutreachStaleSchedulingStateException extends \RuntimeException
{
}
