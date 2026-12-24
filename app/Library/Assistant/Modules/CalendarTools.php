<?php

namespace App\Library\Assistant\Modules;

final class CalendarTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'calendar';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\ScheduleTool::class,
            \App\Library\Assistant\Tools\Calendar\AvailabilityTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\CreateBookingTypeTool::class,
            \App\Library\Assistant\Tools\CreateAppointmentTool::class,
            \App\Library\Assistant\Tools\Calendar\RescheduleAppointmentTool::class,
            \App\Library\Assistant\Tools\Calendar\CancelAppointmentTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['appointment', 'appointments', 'calendar', 'book', 'booking', 'schedule', 'reschedule', 'cancel', 'availability', 'available', 'slot', 'meeting'];
    }
}
