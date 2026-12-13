<?php

namespace App\Library\Snippets;

use App\Models\Appointment;

/**
 * Which booking a snippet's event / payment values are about.
 *
 * `selected` — exactly one applicable booking (chosen by the operator, named by
 *              the automation's trigger, or the contact's only upcoming one).
 * `ambiguous` — several candidates and nothing chose between them: event and
 *              payment values are NOT guessed.
 * `none`     — the contact has no applicable booking.
 */
final readonly class BookingSelection
{
    public const SELECTED = 'selected';

    public const AMBIGUOUS = 'ambiguous';

    public const NONE = 'none';

    /** @param list<Appointment> $candidates */
    public function __construct(
        public string $status,
        public ?Appointment $appointment = null,
        public array $candidates = [],
    ) {
    }
}
