<?php

namespace App\Listeners\Outreach;

use App\Events\Calendar\AppointmentCancelled;
use App\Events\Calendar\AppointmentCompleted;
use App\Events\Calendar\AppointmentNoShow;
use App\Events\Calendar\AppointmentRescheduled;
use App\Events\Calendar\AppointmentScheduled;
use App\Library\AgencyOutreach\OutreachBookingDetector;
use App\Models\Appointment;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Outreach's tap on the Calendar's own appointment lifecycle: whichever door created the appointment
 * (public booking link, the Agency's demo calendar, a manual booking, the Outreach bot, a mobile booking), the
 * one engine dispatches AppointmentScheduled, and the prospect leaves the sales sequence right then -- not at
 * the next inbound message, follow-up job or dashboard visit.
 *
 * It reads the appointment's CURRENT row, so a late, repeated or reordered event is harmless, and it can never
 * fail the booking itself (the event is dispatched after commit; any error is reported and swallowed here).
 */
class SyncOutreachBookingFromAppointment implements ShouldQueue
{
    public int $tries = 1;

    public function __construct(private readonly OutreachBookingDetector $detector)
    {
    }

    public function handleScheduled(AppointmentScheduled $event): void
    {
        $this->sync($event->appointmentId);
    }

    public function handleRescheduled(AppointmentRescheduled $event): void
    {
        $this->sync($event->appointmentId);
    }

    public function handleCancelled(AppointmentCancelled $event): void
    {
        $this->sync($event->appointmentId);
    }

    public function handleCompleted(AppointmentCompleted $event): void
    {
        $this->sync($event->appointmentId);
    }

    public function handleNoShow(AppointmentNoShow $event): void
    {
        $this->sync($event->appointmentId);
    }

    private function sync(int $appointmentId): void
    {
        try {
            $appointment = Appointment::query()->find($appointmentId);

            if ($appointment !== null) {
                $this->detector->record($appointment);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
