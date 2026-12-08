<?php

namespace App\Listeners\Mobile;

use App\Events\Calendar\AppointmentCancelled;
use App\Events\Calendar\AppointmentRescheduled;
use App\Events\Calendar\AppointmentScheduled;
use App\Jobs\Mobile\SendMobileAppointmentPush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

/**
 * Phone push to the staff member an appointment belongs to when it is booked, rescheduled or cancelled, from the Calendar's own
 * lifecycle events (emitted once, after commit). Beside the Automations listeners, never instead of them. Never throws into the booking.
 */
class NotifyMobileOfAppointment implements ShouldQueue
{
    public function handleScheduled(AppointmentScheduled $event): void
    {
        $this->push($event->staffUserId, $event->appointmentId, 'scheduled', $event->occurrenceKey());
    }

    public function handleRescheduled(AppointmentRescheduled $event): void
    {
        $this->push($event->newStaffUserId, $event->appointmentId, 'rescheduled', $event->occurrenceKey());
    }

    public function handleCancelled(AppointmentCancelled $event): void
    {
        $this->push($event->staffUserId, $event->appointmentId, 'cancelled', $event->occurrenceKey());
    }

    /** @param 'scheduled'|'rescheduled'|'cancelled' $kind */
    private function push(int $userId, int $appointmentId, string $kind, string $occurrenceKey): void
    {
        try {
            SendMobileAppointmentPush::dispatch($userId, $appointmentId, $kind, $occurrenceKey);
        } catch (\Throwable $e) {
            Log::warning('mobile_appointment_push_failed', ['exception' => $e::class]);
        }
    }
}
